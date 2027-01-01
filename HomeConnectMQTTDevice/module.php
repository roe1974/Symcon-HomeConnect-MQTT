<?php

/*
 * HomeConnect MQTT Gerät – ein Home-Connect-Hausgerät, lokal über hcpy und MQTT (ohne Cloud)
 *
 * hcpy (https://github.com/hcpy2-0/hcpy) läuft als Docker-Container und schickt jeden Wert des Geräts einzeln
 * an den MQTT-Server von IP-Symcon:  <Präfix>/<Gerät>/state/<Wert>,  …/event/<Ereignis>,  …/LWT
 *
 * Das Modul merkt sich alle Werte, die ankommen, und bietet sie im Formular zur Auswahl an. Zusätzlich rechnet
 * es daraus „aufbereitete“ Werte (Status, Fertig, Restzeit, Ende, Fortschritt, Programm, Phase), weil die Rohwerte
 * der Geräte am Programmende oft stehen bleiben. Die Regeln dafür stammen aus Mitschriften echter Programmläufe.
 *
 * Namen von Variablen, Programmen und Phasen sind fest deutsch: Eine Übersetzung im Modul würde sich nach der
 * Sprache des Servers richten, nicht nach der des Benutzers. Das Formular übersetzt die Konsole über locale.json.
 *
 * Diese Version liest nur. Sie schickt nichts an die Geräte.
 * Schreibt nichts ins Symcon-Meldungslog, nur in die Debug-Ausgabe der Instanz.
 */
class HomeConnectMQTTDevice extends IPSModule
{
    private const MQTT_SERVER = '{C6D2AEB3-6E1F-4B2E-8E69-3A1A00246850}';
    private const BERUHIGEN_MS = 1500;     // so lange wird nach einer Meldung gewartet, bevor neu gerechnet wird (Geräte schicken Werte teils doppelt: erst alt, dann richtig)

    // Zustände der Variable „Status“
    private const AUS = 0;
    private const BEREIT = 1;
    private const LAEUFT = 2;
    private const PAUSE = 3;
    private const FERTIG = 4;
    private const VORGEWAEHLT = 5;
    private const EINGRIFF = 6;
    private const FEHLER = 7;
    private const ABBRUCH = 8;

    private const K_ZUSTAND = 'state/bsh_common_status_operationstate';
    private const K_EINAUS = 'state/bsh_common_setting_powerstate';
    private const K_TUER = 'state/bsh_common_status_doorstate';
    private const K_AKTIV = 'state/bsh_common_root_activeprogram';
    private const K_GEWAEHLT = 'state/bsh_common_root_selectedprogram';
    private const K_REST = 'state/bsh_common_option_remainingprogramtime';
    private const K_FORTSCHRITT = 'state/bsh_common_option_programprogress';
    private const K_GEPLANT = 'state/bsh_common_option_estimatedtotalprogramtime';
    private const VORSCHAU_AB = 300;       // s: kürzere „geplante Dauer“ ist ein Rest vom letzten Lauf, keine Vorschau
    private const VORSCHAU_MS = 60000;     // so oft wird die Vorschau „Ende, wenn jetzt gestartet wird“ nachgeführt
    private const K_PHASE_TROCKNER = 'state/laundrycare_dryer_option_processphase';

    // Werte, die sehr oft kommen: sie werden nicht bei jeder Änderung dauerhaft gesichert
    private const OFT = '/(currenttemperature|elapsedprogramtime|alarmclock|appliancedatetime|appliancetime|wifisignalstrength)$/';

    // Diese Rohwerte sind vorausgewählt, sobald sie das erste Mal ankommen
    private const VORAUSWAHL = '/^(state\/(cooking_oven_option_setpointtemperature|cooking_oven_setting_cavity_\d+_alarmclock|bsh_common_option_elapsedprogramtime|laundrycare_washer_option_temperature|laundrycare_washer_option_spinspeed|laundrycare_dryer_option_dryingtarget)|event\/(cooking_oven_event_cavity_\d+_(alarmclockelapsed|regularpreheatfinished|fastpreheatfinished)|dishcare_dishwasher_event_(saltnearlyempty|rinseaidnearlyempty|machinecarereminder)|laundrycare_washer_event_drumcleanreminder|laundrycare_dryer_event_(condensatecontainerfull|lintfilterfull)))$/';

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Prefix', 'homeconnect');
        $this->RegisterPropertyString('Device', '');
        $this->RegisterPropertyInteger('EventHold', 60);
        $this->RegisterPropertyString('Values', '[]');
        $this->RegisterPropertyString('Programs', '[]');             // eigene Programmnamen: [{Key, Name}]

        $this->RegisterAttributeString('Known', '{}');       // alle je empfangenen Werte: Thema => Typ (b, i, f, s)
        $this->RegisterAttributeString('State', '{}');       // letzter Stand aller Werte (übersteht einen Symcon-Neustart)
        $this->RegisterAttributeString('SeenPrograms', '[]'); // Rohnamen aller Programme, die das Gerät je gemeldet hat
        $this->RegisterAttributeString('Latch', '{}');       // gemerktes „Fertig“, letztes Programm, Ende

        $this->RegisterTimer('Settle', 0, 'HCMQTT_Settle($_IPS[\'TARGET\']);');
        $this->RegisterTimer('EventReset', 0, 'HCMQTT_EventReset($_IPS[\'TARGET\']);');

        $this->ConnectParent(self::MQTT_SERVER);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $praefix = $this->Praefix();
        $geraet = $this->Geraet();

        // Nur Meldungen dieses Geräts und die Meldung „Bridge läuft/läuft nicht“ durchlassen
        if ($geraet === '') {
            $this->SetReceiveDataFilter('.*"Topic":"\x00".*');       // trifft nie zu
        } else {
            $p = str_replace('/', '\\\\?/', preg_quote($praefix));   // „/“ kann im JSON als „\/“ stehen
            $this->SetReceiveDataFilter('.*"Topic":"' . $p . '\\\\?/(LWT|' . preg_quote($geraet) . '\\\\?/[^"]*)".*');
        }
        $this->SetSummary($geraet === '' ? '' : $praefix . '/' . $geraet);

        $this->Profile();
        $this->VariablenPflegen();

        $this->SetStatus($geraet === '' ? IS_INACTIVE : IS_ACTIVE);
        $this->SetBuffer('Pending', '0');
        $this->SetTimerInterval('Settle', 0);
        if ($geraet !== '' && count($this->Stand()) > 0) {
            $this->Auswerten();
        }
    }

    // ------------------------------------------------------------------ Empfang

    public function ReceiveData($JSONString)
    {
        $d = json_decode($JSONString, true);
        if (!is_array($d) || !isset($d['Topic']) || !is_string($d['Topic'])) {
            return '';
        }
        $thema = $this->TeilThema($d['Topic']);
        if ($thema === null) {
            return '';
        }
        $roh = $d['Payload'] ?? '';
        $this->Verarbeiten($thema, is_scalar($roh) ? trim((string) $roh) : (string) json_encode($roh));
        return '';
    }

    // Aus „homeconnect/dryer/state/xyz“ wird „state/xyz“, aus „homeconnect/LWT“ wird „#bridge“.
    // Rückgabe null: gehört nicht zu diesem Gerät.
    private function TeilThema(string $thema): ?string
    {
        $praefix = $this->Praefix();
        $geraet = $this->Geraet();
        if ($geraet === '') {
            return null;
        }
        if ($thema === $praefix . '/LWT') {
            return '#bridge';
        }
        $anfang = $praefix . '/' . $geraet . '/';
        if (strncmp($thema, $anfang, strlen($anfang)) !== 0) {
            return null;
        }
        $rest = substr($thema, strlen($anfang));
        if ($rest === 'LWT' || preg_match('#^(state|event)/[^/]+$#', $rest)) {
            return $rest;
        }
        return null;                                                 // z. B. …/set oder …/refresh
    }

    private function Verarbeiten(string $thema, string $wert): void
    {
        if (strncmp($thema, 'event/', 6) === 0) {                    // {"event_type": "Off"} -> Off
            $e = json_decode($wert, true);
            if (is_array($e) && isset($e['event_type']) && is_scalar($e['event_type'])) {
                $wert = (string) $e['event_type'];
            }
        }

        $sem = 'HCMQTT_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 5000)) {
            $this->SendDebug('Empfang', 'verworfen (belegt): ' . $thema, 0);
            return;
        }
        try {
            $s = $this->Stand();
            $alt = $s[$thema] ?? null;
            if ($alt === $wert) {
                return;
            }
            $this->SendDebug($thema, $wert, 0);

            if (($thema === 'LWT' || $thema === '#bridge') && $wert !== 'online') {
                // Gerät aus oder Bridge weg: alle bisherigen Werte sind ab jetzt alt und zählen für Status und Co. nicht
                // mehr. Sobald das Gerät wieder da ist, schickt hcpy alles neu. Die alten Werte bleiben unter „#alt“
                // liegen, damit das Formular sie zeigen und eine neu angehakte Variable gefüllt werden kann.
                $alte = array_diff_key($s, ['LWT' => 1, '#bridge' => 1, '#alt' => 1]) + (is_array($s['#alt'] ?? null) ? $s['#alt'] : []);
                $s = array_intersect_key($s, ['LWT' => 1, '#bridge' => 1]);
                $s['#alt'] = $alte;
            }
            $s[$thema] = $wert;
            unset($s['#alt'][$thema]);
            $this->StandSichern($s, !preg_match(self::OFT, $thema));

            if (($thema === self::K_AKTIV || $thema === self::K_GEWAEHLT) && !in_array($wert, ['', 'None', '0'], true)) {
                $gesehen = $this->GeseheneProgramme();
                if (!in_array($wert, $gesehen, true) && count($gesehen) < 200) {
                    $gesehen[] = $wert;
                    sort($gesehen);
                    $this->WriteAttributeString('SeenPrograms', json_encode($gesehen));
                }
            }
            if ($thema !== 'LWT' && $thema !== '#bridge') {
                $this->Merken($thema, $wert);
                $this->RohSchreiben($thema, $wert);
            }
            $this->Flanken($thema, $alt, $wert, $s);

            if ($this->GetBuffer('Pending') !== '1') {
                $this->SetBuffer('Pending', '1');
                $this->SetTimerInterval('Settle', self::BERUHIGEN_MS);
            }
        } finally {
            IPS_SemaphoreLeave($sem);
        }
    }

    // Neuer Wert? In die Liste aufnehmen und, wenn vorausgewählt, die Variable anlegen.
    private function Merken(string $thema, string $wert): void
    {
        $b = $this->Bekannt();
        if (isset($b[$thema])) {
            return;
        }
        $b[$thema] = $this->TypVon($thema, $wert);
        ksort($b);
        $this->WriteAttributeString('Known', json_encode($b));

        $auswahl = $this->Auswahl();
        if ($auswahl[$thema] ?? $this->Vorgabe($thema)) {
            $this->MaintainVariable($this->Ident($thema), $this->NameVon($thema), $this->VarTyp($b[$thema]), $this->RohDarstellung($thema, $b[$thema]), 99 + count($b), true);
        }
        if (preg_match('#^state/cooking_oven_status_cavity_\d+_currenttemperature$#', $thema) && ($auswahl['@temperature'] ?? true)) {
            $this->AufbereitetPflegen('@temperature', true);         // gibt es nur beim Backofen
        }
    }

    private function TypVon(string $thema, string $wert): string
    {
        if (strncmp($thema, 'event/', 6) === 0) {
            return 'b';
        }
        if (preg_match('/_root_(active|selected)program$/', $thema)) {
            return 's';                                              // Programmname; ohne Programm kommt „None“ oder „0“
        }
        if ($wert === 'True' || $wert === 'False') {
            return 'b';
        }
        if (preg_match('/^-?\d{1,15}$/', $wert)) {
            return 'i';
        }
        if (preg_match('/^-?\d+\.\d+$/', $wert)) {
            return 'f';
        }
        return 's';
    }

    // Zeiten in Sekunden werden als Dauer angezeigt, Solltemperaturen mit Einheit. Alles andere ohne Darstellung.
    private function RohDarstellung(string $thema, string $typ)
    {
        if ($typ === 'i' && preg_match('/(elapsedprogramtime|alarmclock|estimatedtotalprogramtime|finishinrelative|startinrelative|_option_duration)$/', $thema)) {
            return ['PRESENTATION' => VARIABLE_PRESENTATION_DURATION, 'COUNTDOWN_TYPE' => 0, 'FORMAT' => 3, 'MILLISECONDS' => false];
        }
        if (preg_match('/setpointtemperature$/', $thema)) {
            return $typ === 'i' ? 'HCMQTT.Celsius' : ($typ === 'f' ? '~Temperature' : '');
        }
        return '';
    }

    private function VarTyp(string $typ): int
    {
        return ['b' => VARIABLETYPE_BOOLEAN, 'i' => VARIABLETYPE_INTEGER, 'f' => VARIABLETYPE_FLOAT][$typ] ?? VARIABLETYPE_STRING;
    }

    // Rohwert in seine Variable schreiben (falls ausgewählt). Der Typ bleibt, wie er beim ersten Mal erkannt wurde.
    private function RohSchreiben(string $thema, string $wert): void
    {
        $ident = $this->Ident($thema);
        if (!@$this->GetIDForIdent($ident)) {
            return;
        }
        if (strncmp($thema, 'event/', 6) === 0) {
            $this->EreignisSchreiben($ident, $wert !== 'Off');
            return;
        }
        switch ($this->Bekannt()[$thema] ?? 's') {
            case 'b':
                $this->SetzeWert($ident, in_array(strtolower($wert), ['true', '1', 'on'], true));
                break;
            case 'i':
                $this->SetzeWert($ident, is_numeric($wert) ? (int) round((float) $wert) : 0);
                break;
            case 'f':
                $this->SetzeWert($ident, is_numeric($wert) ? (float) $wert : 0.0);
                break;
            default:
                $this->SetzeWert($ident, $this->IstOption($thema) ? $this->Schoen($wert) : $wert);
        }
    }

    // Vom Benutzer gewählte Optionen (Temperatur, Drehzahl, Trockenziel …) werden lesbar gemacht.
    // Alles andere, vor allem die Werte mit „(roh)“ im Namen, bleibt so, wie das Gerät es meldet.
    private function IstOption(string $thema): bool
    {
        return strpos($thema, '_option_') !== false && substr($this->NameVon($thema), -5) !== '(roh)';
    }

    private function Schoen(string $wert): string
    {
        if (preg_match('/^RPM(\d+)$/', $wert, $m)) {
            return $m[1] . ' U/min';
        }
        if (preg_match('/^GC(\d+)$/', $wert, $m)) {
            return $m[1] . ' °C';
        }
        if (preg_match('/^Min(\d+)$/', $wert, $m)) {
            return $m[1] . ' min';
        }
        return $this->Uebersetzt($wert);
    }

    // Ereignisse stehen an manchen Geräten nur wenige Sekunden an. Damit man sie sieht, bleibt die Variable
    // mindestens die eingestellte Zeit auf „ein“.
    private function EreignisSchreiben(string $ident, bool $an): void
    {
        $halten = max(0, $this->ReadPropertyInteger('EventHold'));
        $h = json_decode($this->GetBuffer('Hold'), true) ?: [];
        $jetzt = $this->Jetzt();
        if ($an) {
            $this->SetzeWert($ident, true);
            if ($halten > 0) {
                $h[$ident] = $jetzt + $halten;
            }
        } elseif (isset($h[$ident]) && $h[$ident] > $jetzt) {
            $this->SetTimerInterval('EventReset', (min($h) - $jetzt) * 1000 + 500);     // später zurücksetzen
            return;
        } else {
            unset($h[$ident]);
            $this->SetzeWert($ident, false);
        }
        $this->SetBuffer('Hold', json_encode($h));
    }

    // Timer: gehaltene Ereignisse zurücksetzen, deren Zeit um ist
    public function EventReset()
    {
        $sem = 'HCMQTT_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 5000)) {
            return;
        }
        try {
            $h = json_decode($this->GetBuffer('Hold'), true) ?: [];
            $s = $this->Stand();
            $jetzt = $this->Jetzt();
            foreach ($this->Bekannt() as $thema => $typ) {
                $ident = $this->Ident($thema);
                if (isset($h[$ident]) && $h[$ident] <= $jetzt) {
                    unset($h[$ident]);
                    if (($s[$thema] ?? 'Off') === 'Off' && @$this->GetIDForIdent($ident)) {
                        $this->SetzeWert($ident, false);
                    }
                }
            }
            $this->SetBuffer('Hold', json_encode($h));
            $offen = array_filter($h, function ($bis) use ($jetzt) {
                return $bis > $jetzt;
            });
            $this->SetTimerInterval('EventReset', count($offen) > 0 ? (min($offen) - $jetzt) * 1000 + 500 : 0);
        } finally {
            IPS_SemaphoreLeave($sem);
        }
    }

    // ------------------------------------------------------------------ Fertig merken

    // „Fertig“ wird gemerkt, weil die Geräte es unterschiedlich und teils nur kurz melden:
    // gesetzt bei Programmende, gelöscht beim Öffnen der Tür, beim nächsten Start oder wenn das Gerät aus ist.
    private function Flanken(string $thema, ?string $alt, string $wert, array $s): void
    {
        $l = $this->Gemerkt();
        $fertig = !empty($l['fin']);
        $neu = $fertig;
        $tuerZu = ($s[self::K_TUER] ?? '') !== 'Open';

        if ($thema === 'LWT' || $thema === '#bridge') {
            if ($wert !== 'online') {
                $neu = false;
            }
        } elseif ($thema === self::K_TUER) {
            if ($wert === 'Open') {
                $neu = false;
            }
        } elseif ($thema === self::K_ZUSTAND) {
            if ($wert === 'Finished' && $tuerZu) {
                $neu = true;
            } elseif ($wert === 'Run' && $alt !== null) {
                $neu = false;                                        // neuer Programmstart
            }
        } elseif (preg_match('/^event\/.*_(programfinished|dryingprocessfinished)$/', $thema)) {
            if ($wert !== 'Off' && $tuerZu) {
                $neu = true;
            }
        } elseif ($thema === self::K_PHASE_TROCKNER) {
            if ($wert === 'FinishedAntiCrease' && $tuerZu) {
                $neu = true;                                         // Trockner: meldet sonst kein „Finished“
            }
        }

        if ($neu !== $fertig) {
            $l['fin'] = $neu;
            $this->WriteAttributeString('Latch', json_encode($l));
        }
    }

    // ------------------------------------------------------------------ Aufbereitete Werte

    // Timer: kurz nach der letzten Meldung neu rechnen
    public function Settle()
    {
        $this->SetTimerInterval('Settle', 0);
        $sem = 'HCMQTT_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 5000)) {
            $this->SetTimerInterval('Settle', self::BERUHIGEN_MS);
            return;
        }
        try {
            $this->SetBuffer('Pending', '0');
            $this->Auswerten();
        } finally {
            IPS_SemaphoreLeave($sem);
        }
    }

    private function Auswerten(): void
    {
        $s = $this->Stand();
        $l = $this->Gemerkt();
        $lVorher = $l;
        $jetzt = $this->Jetzt();

        $verbunden = ($s['#bridge'] ?? 'online') === 'online'
            && (($s['LWT'] ?? '') === 'online' || (!isset($s['LWT']) && count(array_diff_key($s, ['#bridge' => 1, '#alt' => 1])) > 0));
        $fertig = $verbunden && !empty($l['fin']);
        $zustand = $s[self::K_ZUSTAND] ?? '';
        $einaus = $s[self::K_EINAUS] ?? '';
        $an = !in_array($einaus, ['Off', 'Standby', 'MainsOff'], true);

        // Status
        if (!$verbunden) {
            $status = self::AUS;
        } elseif ($fertig) {
            $status = self::FERTIG;
        } elseif (!$an) {
            $status = self::AUS;
        } else {
            switch ($zustand) {
                case 'Run':
                    $status = self::LAEUFT;
                    break;
                case 'Pause':
                    $status = self::PAUSE;
                    break;
                case 'DelayedStart':
                    $status = self::VORGEWAEHLT;
                    break;
                case 'ActionRequired':
                    $status = self::EINGRIFF;
                    break;
                case 'Error':
                    $status = self::FEHLER;
                    break;
                case 'Aborting':
                    $status = self::ABBRUCH;
                    break;
                case 'Inactive':
                    $status = $einaus === 'On' ? self::BEREIT : self::AUS;
                    break;
                case '':                                             // noch nichts vom Gerät gehört
                    $status = $einaus === 'On' ? self::BEREIT : self::AUS;
                    break;
                default:                                             // Ready, Finished (Tür war schon offen)
                    $status = self::BEREIT;
            }
        }
        $inBetrieb = in_array($status, [self::LAEUFT, self::PAUSE, self::VORGEWAEHLT], true);

        // Restzeit, Fortschritt, Ende. Am Programmende bleiben die Rohwerte teils stehen (z. B. 60 s und 97 %),
        // deshalb hier fest 0 und 100 %.
        $rest = $inBetrieb ? max(0, (int) ($s[self::K_REST] ?? 0)) : 0;
        if ($status === self::FERTIG) {
            $fortschritt = 100;
        } else {
            $fortschritt = $inBetrieb ? max(0, min(100, (int) ($s[self::K_FORTSCHRITT] ?? 0))) : 0;
        }
        // Vorschau vor dem Start: Waschmaschine und Trockner melden die geplante Dauer des gewählten Programms.
        // Dann zeigen Restzeit und Ende, was gälte, wenn jetzt gestartet würde.
        $geplant = (int) ($s[self::K_GEPLANT] ?? 0);
        $vorschau = $status === self::BEREIT && $zustand === 'Ready' && $geplant >= self::VORSCHAU_AB;
        if ($vorschau) {
            $rest = $geplant;
        }
        // Ende aus der Symcon-Uhr gerechnet (die Uhr im Gerät kann falsch gehen). Im Lauf ändern kleine
        // Schwankungen von Minute zu Minute den Wert nicht.
        $ende = 0;
        if ($rest > 0) {
            $ende = (int) (round(($jetzt + $rest) / 60) * 60);
            $bisher = (int) ($l['end'] ?? 0);
            if (!$vorschau && $bisher > 0 && abs($ende - $bisher) <= 60) {
                $ende = $bisher;
            }
        }
        $l['end'] = $ende;
        $this->SetTimerInterval('Settle', $vorschau ? self::VORSCHAU_MS : 0);

        // Programm
        $gueltig = function ($p) {
            return is_string($p) && !in_array($p, ['', 'None', '0'], true);
        };
        if ($status === self::AUS) {
            $programm = '';
        } elseif ($status === self::FERTIG) {
            $programm = (string) ($l['prog'] ?? '');                 // das Gerät meldet am Ende schon „kein Programm“
        } elseif ($gueltig($s[self::K_AKTIV] ?? null)) {
            $programm = $s[self::K_AKTIV];
        } elseif ($gueltig($s[self::K_GEWAEHLT] ?? null)) {
            $programm = $s[self::K_GEWAEHLT];
        } else {
            $programm = '';
        }
        if ($inBetrieb && $programm !== '') {
            $l['prog'] = $programm;
        }

        // Phase: nur während des Laufs aussagekräftig (danach bleibt der letzte Wert stehen)
        $phase = '';
        $rohPhase = '';
        foreach ([self::K_PHASE_TROCKNER, 'state/laundrycare_washer_option_processphase', 'state/dishcare_dishwasher_status_programphase'] as $k) {
            if (isset($s[$k])) {
                $rohPhase = $s[$k];
                break;
            }
        }
        if ($rohPhase === '') {
            foreach ($s as $k => $v) {
                if (preg_match('/^state\/.*(processphase|programphase)$/', $k)) {
                    $rohPhase = $v;
                    break;
                }
            }
        }
        if (in_array($status, [self::LAEUFT, self::PAUSE], true) && $rohPhase !== 'None') {
            $phase = $rohPhase;
        } elseif ($status === self::FERTIG && $rohPhase === 'FinishedAntiCrease' && $zustand === 'Run') {
            $phase = $rohPhase;                                      // Trockner dreht noch im Knitterschutz
        }

        // Tür
        $tuer = ['Closed' => 0, 'Open' => 1, 'Locked' => 2][$s[self::K_TUER] ?? ''] ?? null;

        $this->SetzeWert('Connected', $verbunden);
        $this->SetzeWert('State', $status);
        $this->SetzeWert('Finished', $status === self::FERTIG);
        $this->SetzeWert('Remaining', $rest);
        $this->SetzeWert('End', $ende > 0 ? date('H:i', $ende) : '');
        $this->SetzeWert('Progress', $fortschritt);
        $this->SetzeWert('Program', $this->Programmname($programm));
        $this->SetzeWert('Phase', $this->Uebersetzt($phase));
        if ($tuer !== null) {
            $this->SetzeWert('Door', $tuer);
        }

        // Backofen: Die Temperatur kommt nur im Betrieb. Danach bleibt der letzte Wert stehen, deshalb 0, wenn er aus ist.
        foreach ($s as $k => $v) {
            if (preg_match('#^state/cooking_oven_status_cavity_\d+_currenttemperature$#', $k)) {
                $this->SetzeWert('Temperature', $verbunden && $einaus === 'On' && is_numeric($v) ? (float) $v : 0.0);
                break;
            }
        }

        // Die Laufzeit bleibt nach dem Ausschalten auf dem letzten Wert stehen, deshalb 0, wenn das Gerät aus ist
        if ($status === self::AUS && ($this->Bekannt()['state/bsh_common_option_elapsedprogramtime'] ?? '') === 'i') {
            $this->SetzeWert('S_bsh_common_option_elapsedprogramtime', 0);
        }

        if ($l != $lVorher) {
            $this->WriteAttributeString('Latch', json_encode($l));
        }
    }

    // ------------------------------------------------------------------ Variablen

    // Aufbereitete Werte: Schlüssel => [Ident, Name, Typ, Profil/Darstellung, Position, Erklärung]
    private function Aufbereitet(): array
    {
        $a = [
            '@connected' => ['Connected', 'Verbunden', VARIABLETYPE_BOOLEAN, '', 1, 'Gerät ist eingeschaltet und von der Bridge erreichbar'],
            '@state'     => ['State', 'Status', VARIABLETYPE_INTEGER, 'HCMQTT.State', 2, 'Aus, Bereit, Läuft, Pause, Fertig …'],
            '@finished'  => ['Finished', 'Fertig', VARIABLETYPE_BOOLEAN, '', 3, 'Programm fertig, bleibt bis die Tür aufgeht'],
            '@remaining' => ['Remaining', 'Restzeit', VARIABLETYPE_INTEGER, ['PRESENTATION' => VARIABLE_PRESENTATION_DURATION, 'COUNTDOWN_TYPE' => 0, 'FORMAT' => 3, 'MILLISECONDS' => false], 4, 'in Sekunden; vor dem Start die geplante Dauer'],
            '@end'       => ['End', 'Ende', VARIABLETYPE_STRING, '', 5, 'voraussichtliches Ende als Uhrzeit, leer wenn es keines gibt'],
            '@progress'  => ['Progress', 'Fortschritt', VARIABLETYPE_INTEGER, '~Intensity.100', 6, '0 bis 100 %'],
            '@program'   => ['Program', 'Programm', VARIABLETYPE_STRING, '', 7, 'laufendes oder gewähltes Programm'],
            '@phase'     => ['Phase', 'Phase', VARIABLETYPE_STRING, '', 8, 'Programmabschnitt, nur während des Laufs'],
            '@door'      => ['Door', 'Tür', VARIABLETYPE_INTEGER, 'HCMQTT.Door', 9, 'geschlossen, offen, verriegelt'],
        ];
        foreach ($this->Bekannt() as $thema => $typ) {
            if (preg_match('#^state/cooking_oven_status_cavity_\d+_currenttemperature$#', $thema)) {
                $a['@temperature'] = ['Temperature', 'Temperatur', VARIABLETYPE_FLOAT, '~Temperature', 10, 'Backofen, 0 wenn er aus ist'];
                break;
            }
        }
        return $a;
    }

    private function AufbereitetPflegen(string $schluessel, bool $behalten): void
    {
        $a = $this->Aufbereitet();
        if (isset($a[$schluessel])) {
            [$ident, $name, $typ, $profil, $pos] = $a[$schluessel];
            $this->MaintainVariable($ident, $name, $typ, $profil, $pos, $behalten);
        }
    }

    // Alle Variablen nach der Auswahl im Formular anlegen oder löschen
    private function VariablenPflegen(): void
    {
        $auswahl = $this->Auswahl();
        $alt = @$this->GetIDForIdent('End');
        if ($alt && IPS_GetVariable($alt)['VariableType'] !== VARIABLETYPE_STRING) {
            $this->UnregisterVariable('End');                        // bis Build 4 war „Ende“ ein Zeitstempel
        }
        foreach ($this->Aufbereitet() as $schluessel => $a) {
            $this->AufbereitetPflegen($schluessel, $auswahl[$schluessel] ?? true);
        }
        $n = 0;
        foreach ($this->Bekannt() as $thema => $typ) {
            $this->MaintainVariable($this->Ident($thema), $this->NameVon($thema), $this->VarTyp($typ), $this->RohDarstellung($thema, $typ), 100 + $n++, $auswahl[$thema] ?? $this->Vorgabe($thema));
        }
        // Frisch angelegte Rohwert-Variablen gleich füllen
        $s = $this->Stand();
        foreach (array_diff_key($s, ['#alt' => 1]) + (is_array($s['#alt'] ?? null) ? $s['#alt'] : []) as $thema => $wert) {
            if ($thema !== 'LWT' && $thema !== '#bridge' && strncmp($thema, 'event/', 6) !== 0) {
                $this->RohSchreiben($thema, $wert);
            } elseif (strncmp($thema, 'event/', 6) === 0 && $wert !== 'Off' && @$this->GetIDForIdent($this->Ident($thema))) {
                $this->SetzeWert($this->Ident($thema), true);
            }
        }
    }

    private function Profile(): void
    {
        $profile = [
            'HCMQTT.State' => ['Aus', 'Bereit', 'Läuft', 'Pause', 'Fertig', 'Startzeit vorgewählt', 'Eingriff nötig', 'Fehler', 'Abbruch'],
            'HCMQTT.Door'  => ['geschlossen', 'offen', 'verriegelt'],
        ];
        foreach ($profile as $name => $texte) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, VARIABLETYPE_INTEGER);
            }
            foreach ($texte as $wert => $text) {
                IPS_SetVariableProfileAssociation($name, $wert, $text, '', -1);
            }
        }
        if (!IPS_VariableProfileExists('HCMQTT.Celsius')) {
            IPS_CreateVariableProfile('HCMQTT.Celsius', VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileText('HCMQTT.Celsius', '', ' °C');
    }

    // ------------------------------------------------------------------ Formular

    public function GetConfigurationForm()
    {
        $s = $this->Stand();
        $auswahl = $this->Auswahl();
        $zeilen = [];
        foreach ($this->Aufbereitet() as $schluessel => $a) {
            $zeilen[] = [
                'Active' => $auswahl[$schluessel] ?? true,
                'Name'   => $a[1],
                'Value'  => $a[5],
                'Kind'   => 'aufbereitet',
                'Key'    => $schluessel,
            ];
        }
        foreach ($this->Bekannt() as $thema => $typ) {
            $ereignis = strncmp($thema, 'event/', 6) === 0;
            $zeilen[] = [
                'Active' => $auswahl[$thema] ?? $this->Vorgabe($thema),
                'Name'   => $this->NameVon($thema),
                'Value'  => (string) ($s[$thema] ?? $s['#alt'][$thema] ?? ''),
                'Kind'   => $ereignis ? 'Ereignis' : 'Rohwert',
                'Key'    => $thema,
            ];
        }

        // Programmnamen: mitgelieferte, am Gerät gesehene und selbst eingetragene
        $eigen = $this->EigeneProgramme();
        $vorgaben = $this->Vorgaben();
        $roh = array_unique(array_merge(array_keys($vorgaben), $this->GeseheneProgramme(), array_keys($eigen)));
        sort($roh, SORT_NATURAL | SORT_FLAG_CASE);
        $programme = [];
        foreach ($roh as $r) {
            $r = (string) $r;
            $name = ($eigen[$r] ?? '') !== '' ? $eigen[$r] : ($vorgaben[$r] ?? $r);
            $programme[] = ['Key' => $r, 'Name' => $name];
        }

        $verbunden = ($s['#bridge'] ?? 'online') === 'online' && ($s['LWT'] ?? '') === 'online';
        $info = $this->Geraet() === ''
            ? 'Bitte den Gerätenamen eintragen oder die Instanz über den Konfigurator anlegen.'
            : sprintf('Erkannt: %s. Verbunden: %s. Bekannte Werte: %d.', $this->Geraeteart(), $verbunden ? 'ja' : 'nein', count($this->Bekannt()));

        $form = [
            'elements' => [
                ['type' => 'RowLayout', 'items' => [
                    ['type' => 'ValidationTextBox', 'name' => 'Prefix', 'caption' => 'MQTT-Präfix von hcpy', 'width' => '250px'],
                    ['type' => 'ValidationTextBox', 'name' => 'Device', 'caption' => 'Gerätename in hcpy (z. B. washer)', 'width' => '300px'],
                    ['type' => 'NumberSpinner', 'name' => 'EventHold', 'caption' => 'Ereignisse mindestens anzeigen', 'suffix' => 'Sekunden', 'minimum' => 0, 'maximum' => 3600],
                ]],
                ['type' => 'Label', 'caption' => 'Für jeden angehakten Wert gibt es eine Variable. Wird der Haken entfernt, wird die Variable beim Übernehmen gelöscht. Neue Werte erscheinen hier, sobald das Gerät sie zum ersten Mal meldet.'],
                [
                    'type'                        => 'List',
                    'name'                        => 'Values',
                    'caption'                     => 'Werte',
                    'rowCount'                    => 20,
                    'add'                         => false,
                    'delete'                      => false,
                    'loadValuesFromConfiguration' => false,
                    'columns'                     => [
                        ['caption' => 'Variable', 'name' => 'Active', 'width' => '90px', 'add' => false, 'edit' => ['type' => 'CheckBox']],
                        ['caption' => 'Name', 'name' => 'Name', 'width' => '260px', 'add' => ''],
                        ['caption' => 'Aktuell / Bedeutung', 'name' => 'Value', 'width' => '320px', 'add' => ''],
                        ['caption' => 'Art', 'name' => 'Kind', 'width' => '110px', 'add' => ''],
                        ['caption' => 'Schlüssel', 'name' => 'Key', 'width' => 'auto', 'add' => '', 'save' => true],
                    ],
                    'values'                      => $zeilen,
                ],
                ['type' => 'ExpansionPanel', 'caption' => 'Programmnamen', 'items' => [
                    ['type' => 'Label', 'caption' => 'So heißen die Programme in der Variable „Programm“. Die Namen hängen von Marke und Modell ab: Trage hier ein, was auf deinem Gerät steht. Neue Programme erscheinen in der Liste, sobald sie am Gerät einmal gewählt wurden.'],
                    [
                        'type'                        => 'List',
                        'name'                        => 'Programs',
                        'caption'                     => 'Programmnamen',
                        'rowCount'                    => 12,
                        'add'                         => false,
                        'delete'                      => false,
                        'loadValuesFromConfiguration' => false,
                        'columns'                     => [
                            ['caption' => 'Meldung des Geräts', 'name' => 'Key', 'width' => '300px', 'add' => '', 'save' => true],
                            ['caption' => 'Name', 'name' => 'Name', 'width' => 'auto', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                        ],
                        'values'                      => $programme,
                    ],
                ]],
            ],
            'actions' => [
                ['type' => 'Label', 'caption' => $info],
                ['type' => 'RowLayout', 'items' => [
                    ['type' => 'Button', 'caption' => 'Anonymen Export herunterladen', 'onClick' => 'echo HCMQTT_Export($id);', 'download' => 'homeconnect-mqtt-export.txt'],
                    ['type' => 'Button', 'caption' => 'Werteliste leeren', 'onClick' => 'HCMQTT_ResetList($id);', 'confirm' => 'Die Liste der bekannten Werte wird geleert. Variablen bleiben erhalten. Die Liste füllt sich neu, sobald das Gerät wieder Werte meldet (am schnellsten nach einem Neustart des hcpy-Containers). Fortfahren?'],
                ]],
                ['type' => 'Label', 'caption' => 'Fehlen Werte? hcpy schickt nur Änderungen. Nach einem Neustart des hcpy-Containers kommen alle Werte einmal komplett.'],
            ],
            'status' => [],
        ];
        return json_encode($form);
    }

    // Liste aller Werte ohne persönliche Angaben, zum Melden neuer Gerätetypen. Rückgabe: Data-URL für den Download.
    public function Export()
    {
        $s = $this->Stand();
        $zeilen = [
            'HomeConnect MQTT – Export',
            'Geräteart: ' . $this->Geraeteart(),
            'Bekannte Werte: ' . count($this->Bekannt()),
            '',
        ];
        foreach ($this->Bekannt() as $thema => $typ) {
            $wert = (string) ($s[$thema] ?? $s['#alt'][$thema] ?? '');
            if (preg_match('/(mac|serial|deviceid|deviceinfo|ssid|ipv4|ipv6|address|hostname|shipsn|fdstring|vib|customerindex|e_nr|enumber)/i', $thema)) {
                $wert = '(entfernt)';
            }
            $zeilen[] = $thema . ' [' . $typ . '] = ' . $wert;
        }
        return 'data:text/plain;base64,' . base64_encode(implode("\n", $zeilen) . "\n");
    }

    public function ResetList()
    {
        $sem = 'HCMQTT_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 5000)) {
            return;
        }
        try {
            $this->WriteAttributeString('Known', '{}');
            $this->WriteAttributeString('State', '{}');
            $this->SetBuffer('State', '{}');
        } finally {
            IPS_SemaphoreLeave($sem);
        }
        $this->ReloadForm();
    }

    // ------------------------------------------------------------------ Hilfen

    // Uhrzeit als eigene Funktion, damit sie sich im Test vorgeben lässt
    protected function Jetzt(): int
    {
        return time();
    }

    private function Praefix(): string
    {
        return trim($this->ReadPropertyString('Prefix'), "/ \t");
    }

    private function Geraet(): string
    {
        return trim($this->ReadPropertyString('Device'), "/ \t");
    }

    private function Stand(): array
    {
        $b = $this->GetBuffer('State');
        if ($b === '') {
            $b = $this->ReadAttributeString('State');                // nach einem Symcon-Neustart
            $this->SetBuffer('State', $b);
        }
        $s = json_decode($b, true);
        return is_array($s) ? $s : [];
    }

    private function StandSichern(array $s, bool $dauerhaft): void
    {
        $j = json_encode($s);
        $this->SetBuffer('State', $j);
        if ($dauerhaft) {
            $this->WriteAttributeString('State', $j);
        }
    }

    private function Bekannt(): array
    {
        $b = json_decode($this->ReadAttributeString('Known'), true);
        return is_array($b) ? $b : [];
    }

    private function Gemerkt(): array
    {
        $l = json_decode($this->ReadAttributeString('Latch'), true);
        return is_array($l) ? $l : [];
    }

    // Auswahl aus dem Formular: Schlüssel => angehakt
    private function Auswahl(): array
    {
        $a = [];
        $liste = json_decode($this->ReadPropertyString('Values'), true);
        foreach (is_array($liste) ? $liste : [] as $z) {
            if (is_array($z) && isset($z['Key'])) {
                $a[(string) $z['Key']] = !empty($z['Active']);
            }
        }
        return $a;
    }

    private function Vorgabe(string $thema): bool
    {
        return (bool) preg_match(self::VORAUSWAHL, $thema);
    }

    private function Ident(string $thema): string
    {
        $ereignis = strncmp($thema, 'event/', 6) === 0;
        return ($ereignis ? 'E_' : 'S_') . preg_replace('/[^A-Za-z0-9_]/', '_', substr($thema, $ereignis ? 6 : 6));
    }

    private function Namen(): array
    {
        static $namen = null;
        if ($namen === null) {
            $namen = json_decode((string) @file_get_contents(__DIR__ . '/../libs/names.json'), true);
            if (!is_array($namen)) {
                $namen = [];
            }
        }
        return $namen;
    }

    private function NameVon(string $thema): string
    {
        $n = $this->Namen()['keys'][$thema] ?? null;
        return $n !== null ? $n : substr($thema, 6);
    }

    // Programm- und Phasennamen: bekannte übersetzen, unbekannte so lassen, wie das Gerät sie meldet
    private function Uebersetzt(string $wert): string
    {
        $n = $this->Namen()['values'][$wert] ?? null;
        return $n !== null ? $n : $wert;
    }

    // Programmname: zuerst die eigene Tabelle aus dem Formular, dann die mitgelieferte Liste, sonst der Rohname.
    private function Programmname(string $wert): string
    {
        if ($wert === '') {
            return '';
        }
        $eigen = $this->EigeneProgramme()[$wert] ?? '';
        if ($eigen !== '' && $eigen !== $wert) {
            return $eigen;
        }
        return $this->Vorgaben()[$wert] ?? $wert;
    }

    // Mitgelieferte Programmnamen für die erkannte Geräteart. Sie stehen je Geräteart, weil derselbe Rohname je nach
    // Gerät anders heißt (NightWash: am Geschirrspüler „Flüster 50°“, an der Waschmaschine „Nacht Waschen Mix“).
    private function Vorgaben(): array
    {
        $art = $this->Geraeteart();
        $programme = $this->Namen()['programs'] ?? [];
        $v = [];
        foreach ($art === 'Waschtrockner' ? ['Trockner', 'Waschmaschine', 'Waschtrockner'] : [$art] as $a) {
            $v = array_merge($v, $programme[$a] ?? []);
        }
        return $v;
    }

    // Eigene Namen aus dem Formular: Rohname => Name
    private function EigeneProgramme(): array
    {
        $e = [];
        $liste = json_decode($this->ReadPropertyString('Programs'), true);
        foreach (is_array($liste) ? $liste : [] as $z) {
            if (is_array($z) && isset($z['Key'])) {
                $e[(string) $z['Key']] = trim((string) ($z['Name'] ?? ''));
            }
        }
        return $e;
    }

    private function GeseheneProgramme(): array
    {
        $g = json_decode($this->ReadAttributeString('SeenPrograms'), true);
        return is_array($g) ? $g : [];
    }

    // Die Geräteart ergibt sich aus den Namen der Werte, nicht aus dem Gerätenamen
    private function Geraeteart(): string
    {
        $arten = [
            'laundrycare_washerdryer_'        => 'Waschtrockner',
            'laundrycare_washer_'             => 'Waschmaschine',
            'laundrycare_dryer_'              => 'Trockner',
            'dishcare_dishwasher_'            => 'Geschirrspüler',
            'cooking_oven_'                   => 'Backofen',
            'cooking_hob_'                    => 'Kochfeld',
            'cooking_hood_'                   => 'Dunstabzug',
            'cooking_common_'                 => 'Dunstabzug',
            'refrigeration_'                  => 'Kühlgerät',
            'consumerproducts_coffeemaker_'   => 'Kaffeevollautomat',
            'consumerproducts_cleaningrobot_' => 'Saugroboter',
        ];
        $gefunden = [];
        foreach (array_keys($this->Bekannt()) as $thema) {
            $k = substr($thema, 6);
            foreach ($arten as $anfang => $art) {
                if (strncmp($k, $anfang, strlen($anfang)) === 0) {
                    $gefunden[$art] = true;
                    break;
                }
            }
        }
        if (isset($gefunden['Waschmaschine'], $gefunden['Trockner'])) {
            return 'Waschtrockner';
        }
        return count($gefunden) > 0 ? array_key_first($gefunden) : 'unbekannt';
    }

    // Nur schreiben, wenn es die Variable gibt und sich der Wert ändert
    private function SetzeWert(string $ident, $wert): void
    {
        if (!@$this->GetIDForIdent($ident)) {
            return;
        }
        if ($this->GetValue($ident) !== $wert) {
            $this->SetValue($ident, $wert);
        }
    }
}

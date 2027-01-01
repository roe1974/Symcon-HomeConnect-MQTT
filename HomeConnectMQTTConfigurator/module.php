<?php

/*
 * HomeConnect MQTT Konfigurator – zeigt die Hausgeräte, die hcpy über MQTT meldet, und legt die Instanzen an
 *
 * Ein Gerät erscheint, sobald irgendeine Meldung von ihm ankommt (<Präfix>/<Gerät>/…). hcpy schickt nur
 * Änderungen: Ein Gerät, das gerade nichts meldet, taucht erst auf, wenn es eingeschaltet wird oder der
 * hcpy-Container neu startet.
 *
 * Schreibt nichts ins Symcon-Meldungslog.
 */
class HomeConnectMQTTConfigurator extends IPSModule
{
    private const MQTT_SERVER = '{C6D2AEB3-6E1F-4B2E-8E69-3A1A00246850}';
    private const GERAET = '{AA1C5142-B4AB-4202-A488-A8245CE48B19}';

    private const ARTEN = [
        'laundrycare_washerdryer_'        => 'Waschtrockner',
        'laundrycare_washer_'             => 'Waschmaschine',
        'laundrycare_dryer_'              => 'Trockner',
        'dishcare_dishwasher_'            => 'Geschirrspüler',
        'cooking_oven_'                   => 'Backofen',
        'cooking_hob_'                    => 'Kochfeld',
        'cooking_hood_'                   => 'Dunstabzug',
        'refrigeration_'                  => 'Kühlgerät',
        'consumerproducts_coffeemaker_'   => 'Kaffeevollautomat',
        'consumerproducts_cleaningrobot_' => 'Saugroboter',
    ];

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Prefix', 'homeconnect');
        $this->RegisterAttributeString('Devices', '{}');             // Gerätename => Geräteart ('' = noch unbekannt)

        $this->ConnectParent(self::MQTT_SERVER);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $p = str_replace('/', '\\\\?/', preg_quote($this->Praefix()));
        $this->SetReceiveDataFilter('.*"Topic":"' . $p . '\\\\?/[^"/\\\\]+\\\\?/[^"]*".*');
        $this->SetSummary($this->Praefix());
    }

    public function ReceiveData($JSONString)
    {
        $d = json_decode($JSONString, true);
        if (!is_array($d) || !isset($d['Topic']) || !is_string($d['Topic'])) {
            return '';
        }
        $anfang = $this->Praefix() . '/';
        if (strncmp($d['Topic'], $anfang, strlen($anfang)) !== 0) {
            return '';
        }
        $teile = explode('/', substr($d['Topic'], strlen($anfang)));
        if (count($teile) < 2 || $teile[0] === '') {
            return '';
        }
        $name = $teile[0];
        if (!($teile[1] === 'LWT' && count($teile) === 2) && !(in_array($teile[1], ['state', 'event'], true) && count($teile) === 3)) {
            return '';
        }

        $art = '';
        if (count($teile) === 3) {
            foreach (self::ARTEN as $vorne => $a) {
                if (strncmp($teile[2], $vorne, strlen($vorne)) === 0) {
                    $art = $a;
                    break;
                }
            }
        }

        // Der Puffer spart das Lesen des Attributs bei jeder Meldung
        $merk = $this->GetBuffer('Seen');
        $g = json_decode($merk === '' ? $this->ReadAttributeString('Devices') : $merk, true) ?: [];
        $bisher = $g[$name] ?? null;
        $neu = $bisher;
        if ($bisher === null) {
            $neu = $art;
        } elseif ($art !== '' && $art !== $bisher) {
            // Waschmaschine + Trockner im selben Gerät = Waschtrockner
            $paar = [$art, $bisher];
            sort($paar);
            $neu = ($paar === ['Trockner', 'Waschmaschine'] || $bisher === 'Waschtrockner') ? 'Waschtrockner' : ($bisher === '' ? $art : $bisher);
        }
        if ($neu !== $bisher) {
            $g[$name] = $neu;
            ksort($g);
            $this->WriteAttributeString('Devices', json_encode($g));
            $this->SetBuffer('Seen', json_encode($g));
        } elseif ($merk === '') {
            $this->SetBuffer('Seen', json_encode($g));
        }
        return '';
    }

    public function GetConfigurationForm()
    {
        $praefix = $this->Praefix();
        $g = json_decode($this->ReadAttributeString('Devices'), true) ?: [];

        // Vorhandene Instanzen mit demselben Präfix
        $vorhanden = [];
        foreach (IPS_GetInstanceListByModuleID(self::GERAET) as $id) {
            if (trim((string) IPS_GetProperty($id, 'Prefix'), "/ \t") === $praefix) {
                $vorhanden[trim((string) IPS_GetProperty($id, 'Device'), "/ \t")] = $id;
            }
        }

        $zeilen = [];
        foreach ($g as $name => $art) {
            $zeilen[] = [
                'address'    => $name,
                'name'       => $art !== '' ? $this->Translate($art) : $name,
                'kind'       => $art !== '' ? $this->Translate($art) : $this->Translate('noch unbekannt'),
                'instanceID' => $vorhanden[$name] ?? 0,
                'create'     => [
                    'moduleID'      => self::GERAET,
                    'configuration' => ['Prefix' => $praefix, 'Device' => (string) $name],
                ],
            ];
            unset($vorhanden[$name]);
        }
        foreach ($vorhanden as $name => $id) {                       // Instanz da, aber das Gerät hat sich (noch) nicht gemeldet
            $zeilen[] = ['address' => $name, 'name' => $name, 'kind' => $this->Translate('hat sich noch nicht gemeldet'), 'instanceID' => $id];
        }

        return json_encode([
            'elements' => [
                ['type' => 'ValidationTextBox', 'name' => 'Prefix', 'caption' => $this->Translate('MQTT-Präfix von hcpy')],
            ],
            'actions' => [
                [
                    'type'     => 'Configurator',
                    'name'     => 'Devices',
                    'caption'  => $this->Translate('Gefundene Geräte'),
                    'rowCount' => 10,
                    'delete'   => true,
                    'sort'     => ['column' => 'address', 'direction' => 'ascending'],
                    'columns'  => [
                        ['caption' => $this->Translate('Gerätename in hcpy'), 'name' => 'address', 'width' => '250px'],
                        ['caption' => $this->Translate('Name'), 'name' => 'name', 'width' => 'auto'],
                        ['caption' => $this->Translate('Geräteart'), 'name' => 'kind', 'width' => '250px'],
                    ],
                    'values'   => $zeilen,
                ],
                ['type' => 'Label', 'caption' => $this->Translate('Fehlt ein Gerät? hcpy schickt nur Änderungen. Gerät einschalten oder den hcpy-Container neu starten, dann dieses Fenster neu öffnen.')],
                ['type' => 'Button', 'caption' => $this->Translate('Liste leeren'), 'onClick' => 'HCMQTTC_ClearList($id);', 'confirm' => $this->Translate('Die Liste der gefundenen Geräte wird geleert. Instanzen bleiben erhalten. Fortfahren?')],
            ],
            'status' => [],
        ]);
    }

    public function ClearList()
    {
        $this->WriteAttributeString('Devices', '{}');
        $this->SetBuffer('Seen', '{}');
        $this->ReloadForm();
    }

    private function Praefix(): string
    {
        return trim($this->ReadPropertyString('Prefix'), "/ \t");
    }
}

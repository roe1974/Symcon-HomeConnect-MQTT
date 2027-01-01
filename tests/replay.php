<?php

/*
 * Spielt eine Mitschrift von MQTT-Meldungen durch das Gerätemodul und zeigt, wie sich die
 * aufbereiteten Werte dabei ändern. Braucht die offiziellen Stubs: https://github.com/symcon/SymconStubs
 *
 *   php tests/replay.php <Pfad zu SymconStubs> <Jahr der ersten Zeile> <mitschrift.txt> [weitere, in zeitlicher Folge]
 *
 * Zeilenformat der Mitschrift:  27.12. 12:19:27 oven/state/bsh_common_status_operationstate = Run
 */

if ($argc < 4) {
    fwrite(STDERR, "Aufruf: php tests/replay.php <SymconStubs> <Jahr> <mitschrift.txt> …\n");
    exit(2);
}
require_once $argv[1] . '/autoload.php';
date_default_timezone_set('Europe/Vienna');

IPS\Kernel::reset();
IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/library.json');

const TEST_DEVICE = '{0D3C7E0A-6C1B-4E0E-8C3E-5A5B0B7E4F22}';
const RX = '{7F7632D9-FA40-4F38-8DEA-C83CD4325A32}';
const STATUS = ['Aus', 'Bereit', 'Läuft', 'Pause', 'Fertig', 'Vorgewählt', 'Eingriff', 'Fehler', 'Abbruch'];
const TUER = ['zu', 'offen', 'verriegelt'];

$jahr = (int) $argv[2];
$zeilen = [];
$monat = 0;
foreach (array_slice($argv, 3) as $datei) {
    foreach (file($datei, FILE_IGNORE_NEW_LINES) as $z) {
        if (preg_match('#^(\d\d)\.(\d\d)\. (\d\d):(\d\d):(\d\d) ([^/ ]+)/(\S+) = (.*)$#', $z, $m)) {
            if ((int) $m[2] < $monat) {
                $jahr++;                                             // Mitschrift geht über den Jahreswechsel
            }
            $monat = (int) $m[2];
            $zeilen[] = [mktime((int) $m[3], (int) $m[4], (int) $m[5], $monat, (int) $m[1], $jahr), $m[6], $m[7], $m[8]];
        }
    }
}
usort($zeilen, function ($a, $b) {
    return $a[0] <=> $b[0];
});

$geraete = [];      // Name => [ID, Schnittstelle, Settle fällig, EventReset fällig, letzte Ausgabe]
$zeile = function (string $name) use (&$geraete) {
    $g = $geraete[$name][1];
    $rest = (int) $g->Wert('Remaining');
    $ende = (string) $g->Wert('End');
    $t = getenv('OHNE_TEMP') ? null : $g->Wert('Temperature');
    return sprintf(
        '%-10s %-10s fertig=%d rest=%d:%02d ende=%s %3d%% prog=%-12s phase=%-22s tür=%-10s verb=%d%s',
        $name,
        STATUS[$g->Wert('State')] ?? '?',
        $g->Wert('Finished'),
        intdiv($rest, 3600),
        intdiv($rest % 3600, 60),
        $ende !== '' ? $ende : '--:--',
        $g->Wert('Progress'),
        $g->Wert('Program'),
        $g->Wert('Phase'),
        TUER[$g->Wert('Door')] ?? '?',
        $g->Wert('Connected'),
        $t === null ? '' : sprintf(' temp=%d', $t)
    );
};
$faellig = function (int $bis) use (&$geraete, $zeile) {
    foreach ($geraete as $name => &$g) {
        foreach ([2 => 'Settle', 3 => 'EventReset'] as $i => $timer) {
            while ($g[$i] !== null && $g[$i] <= $bis) {
                TestDevice::$uhr = $g[$i];
                $timer === 'Settle' ? HCMQTT_Settle($g[0]) : HCMQTT_EventReset($g[0]);
                $ms = $g[1]->TimerMs($timer);
                $g[$i] = $ms > 0 ? TestDevice::$uhr + (int) ceil($ms / 1000) : null;
                if ($timer === 'Settle') {
                    $neu = $zeile($name);
                    if ($neu !== $g[4]) {
                        echo date('d.m. H:i:s', TestDevice::$uhr) . '  ' . $neu . "\n";
                        $g[4] = $neu;
                    }
                }
            }
        }
    }
    unset($g);
};

foreach ($zeilen as [$zeit, $name, $thema, $wert]) {
    $faellig($zeit - 1);
    if (!isset($geraete[$name])) {
        $id = IPS_CreateInstance(TEST_DEVICE);
        IPS_SetProperty($id, 'Device', $name);
        IPS_ApplyChanges($id);
        $geraete[$name] = [$id, IPS\InstanceManager::getInstanceInterface($id), null, null, ''];
    }
    [$id, $g] = $geraete[$name];
    TestDevice::$uhr = $zeit;
    $json = json_encode(['DataID' => RX, 'PacketType' => 3, 'QualityOfService' => 0, 'Retain' => true, 'Topic' => 'homeconnect/' . $name . '/' . $thema, 'Payload' => $wert], JSON_UNESCAPED_SLASHES);
    if (preg_match('/^' . str_replace('/', '\/', $g->GetReceiveDataFilter()) . '$/', $json) !== 1) {
        echo "FILTER LÄSST NICHT DURCH: $json\n";
        continue;
    }
    $g->ReceiveData($json);
    foreach ([2 => 'Settle', 3 => 'EventReset'] as $i => $timer) {
        $ms = $g->TimerMs($timer);
        if ($ms > 0) {
            $neu = $zeit + (int) ceil($ms / 1000);
            $geraete[$name][$i] = $geraete[$name][$i] === null ? $neu : min($geraete[$name][$i], $neu);
        } elseif ($ms === 0) {
            $geraete[$name][$i] = null;
        }
    }
}
$faellig(PHP_INT_MAX - 10);

echo "\nVariablen je Gerät:\n";
foreach ($geraete as $name => $g) {
    $v = [];
    foreach (IPS_GetChildrenIDs($g[0]) as $cid) {
        $v[] = IPS_GetObject($cid)['ObjectIdent'];
    }
    sort($v);
    echo sprintf("%-10s %2d: %s\n", $name, count($v), implode(', ', $v));
}

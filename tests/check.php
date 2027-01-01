<?php

/*
 * Einzelprüfungen für beide Module. Braucht die offiziellen Stubs: https://github.com/symcon/SymconStubs
 *
 *   php tests/check.php <Pfad zu SymconStubs>
 */

require_once $argv[1] . '/autoload.php';

IPS\Kernel::reset();
IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');       // prüft nebenbei library.json und module.json
IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/library.json');

const TEST_DEVICE = '{0D3C7E0A-6C1B-4E0E-8C3E-5A5B0B7E4F22}';
const RX = '{7F7632D9-FA40-4F38-8DEA-C83CD4325A32}';

$fehler = 0;
function pruefe(string $was, $ist, $soll): void
{
    global $fehler;
    $ok = $ist === $soll;
    if (!$ok) {
        $fehler++;
    }
    echo ($ok ? 'OK     ' : 'FEHLER ') . $was . ($ok ? '' : '  ist=' . json_encode($ist) . ' soll=' . json_encode($soll)) . "\n";
}
function paket(string $thema, string $wert, bool $maskiert = false): string
{
    return json_encode(['DataID' => RX, 'PacketType' => 3, 'QualityOfService' => 0, 'Retain' => true, 'Topic' => $thema, 'Payload' => $wert], $maskiert ? 0 : JSON_UNESCAPED_SLASHES);
}
function sende($g, string $thema, string $wert, bool $maskiert = false): bool
{
    $json = paket($thema, $wert, $maskiert);
    if (preg_match('/^' . str_replace('/', '\/', $g->GetReceiveDataFilter()) . '$/', $json) !== 1) {
        return false;
    }
    $g->ReceiveData($json);
    return true;
}
function neu(string $name)
{
    $id = IPS_CreateInstance(TEST_DEVICE);
    IPS_SetProperty($id, 'Device', $name);
    IPS_ApplyChanges($id);
    return [$id, IPS\InstanceManager::getInstanceInterface($id)];
}

// ---------------------------------------------------------------- Filter
[$id, $g] = neu('oven');
TestDevice::$uhr = 1000;
pruefe('Filter: eigenes Gerät', sende($g, 'homeconnect/oven/state/bsh_common_setting_powerstate', 'On'), true);
pruefe('Filter: eigenes Gerät, „/“ maskiert', sende($g, 'homeconnect/oven/state/bsh_common_status_doorstate', 'Closed', true), true);
pruefe('Filter: Bridge-LWT', sende($g, 'homeconnect/LWT', 'online'), true);
pruefe('Filter: anderes Gerät bleibt draußen', sende($g, 'homeconnect/washer/state/x_y', '1'), false);
pruefe('Filter: ähnlicher Name bleibt draußen', sende($g, 'homeconnect/oven2/state/x_y', '1'), false);
pruefe('Filter: anderes Präfix bleibt draußen', sende($g, 'zigbee2mqtt/oven/state/x_y', '1'), false);
sende($g, 'homeconnect/oven/set', '{"uid":1}');
sende($g, 'homeconnect/oven/LWT', 'online');
HCMQTT_Settle($id);
pruefe('Tür aus maskiertem Thema angekommen', $g->Wert('Door'), 0);

// ---------------------------------------------------------------- Ereignis halten (Küchenwecker steht nur Sekunden an)
$e = 'E_cooking_oven_event_cavity_001_alarmclockelapsed';
$t = 'homeconnect/oven/event/cooking_oven_event_cavity_001_alarmclockelapsed';
sende($g, $t, '{"event_type": "Off"}');
pruefe('Ereignis-Variable angelegt (vorausgewählt)', $g->Wert($e), false);
TestDevice::$uhr = 2000;
sende($g, $t, '{"event_type": "Present"}');
pruefe('Ereignis ein', $g->Wert($e), true);
TestDevice::$uhr = 2007;
sende($g, $t, '{"event_type": "Off"}');
pruefe('Ereignis bleibt nach 7 s noch ein', $g->Wert($e), true);
pruefe('Timer zum Zurücksetzen läuft', $g->TimerMs('EventReset') > 0, true);
TestDevice::$uhr = 2061;
HCMQTT_EventReset($id);
pruefe('Ereignis nach 60 s aus', $g->Wert($e), false);
pruefe('Timer wieder aus', $g->TimerMs('EventReset'), 0);

// ---------------------------------------------------------------- Backofen: Temperatur, Status
sende($g, 'homeconnect/oven/state/cooking_oven_status_cavity_001_currenttemperature', '182');
sende($g, 'homeconnect/oven/state/bsh_common_status_operationstate', 'Run');
sende($g, 'homeconnect/oven/state/bsh_common_root_activeprogram', '3DHotAir');
HCMQTT_Settle($id);
pruefe('Ofen läuft', $g->Wert('State'), 2);
pruefe('Ofen Temperatur', $g->Wert('Temperature'), 182.0);
sende($g, 'homeconnect/oven/state/bsh_common_option_elapsedprogramtime', '2563');
sende($g, 'homeconnect/oven/state/cooking_oven_option_setpointtemperature', '180');
pruefe('Ofen Laufzeit im Betrieb', $g->Wert('S_bsh_common_option_elapsedprogramtime'), 2563);
pruefe('Ofen Programm', $g->Wert('Program'), '3D Heißluft');
sende($g, 'homeconnect/oven/state/bsh_common_setting_powerstate', 'Standby');
sende($g, 'homeconnect/oven/state/bsh_common_status_operationstate', 'Inactive');
sende($g, 'homeconnect/oven/state/bsh_common_root_activeprogram', 'None');
HCMQTT_Settle($id);
pruefe('Ofen aus', $g->Wert('State'), 0);
pruefe('Ofen Temperatur 0, wenn aus', $g->Wert('Temperature'), 0.0);
pruefe('Ofen Programm leer', $g->Wert('Program'), '');
pruefe('Ofen Laufzeit 0, wenn aus', $g->Wert('S_bsh_common_option_elapsedprogramtime'), 0);
$v = IPS_GetVariable(IPS_GetObjectIDByIdent('S_cooking_oven_option_setpointtemperature', $id));
pruefe('Solltemperatur mit Profil', [$g->Wert('S_cooking_oven_option_setpointtemperature'), $v['VariableProfile'] ?? ($v['VariablePresentation']['PROFILE'] ?? '?')], [180, 'HCMQTT.Celsius']);

// ---------------------------------------------------------------- Neustart von Symcon mitten im Lauf
[$idW, $w] = neu('washer');

// Vorschau vor dem Start: geplante Dauer als Restzeit, Ende = jetzt + Dauer, jede Minute nachgeführt
TestDevice::$uhr = mktime(18, 36, 0, 1, 1, 2027);
foreach ([['LWT', 'online'], ['state/bsh_common_status_operationstate', 'Ready'], ['state/bsh_common_root_selectedprogram', 'Cotton'], ['state/bsh_common_option_estimatedtotalprogramtime', '10620'], ['state/laundrycare_washer_option_spinspeed', 'RPM1400'], ['state/laundrycare_washer_option_temperature', 'GC60']] as [$k, $v]) {
    sende($w, 'homeconnect/washer/' . $k, $v);
}
HCMQTT_Settle($idW);
pruefe('Vorschau: Bereit, Restzeit = geplante Dauer, Ende als Uhrzeit', [$w->Wert('State'), $w->Wert('Remaining'), $w->Wert('End')], [1, 10620, '21:33']);
pruefe('Vorschau: Timer läuft im Minutentakt', $w->TimerMs('Settle'), 60000);
TestDevice::$uhr += 60;
HCMQTT_Settle($idW);
pruefe('Vorschau: Ende wandert mit der Uhr', $w->Wert('End'), '21:34');
pruefe('Optionswerte lesbar', [$w->Wert('S_laundrycare_washer_option_spinspeed'), $w->Wert('S_laundrycare_washer_option_temperature')], ['1400 U/min', '60 °C']);
foreach ([['LWT', 'online'], ['state/bsh_common_status_operationstate', 'Run'], ['state/bsh_common_root_activeprogram', 'Cotton'], ['state/bsh_common_option_remainingprogramtime', '3600'], ['state/bsh_common_option_programprogress', '40'], ['state/bsh_common_status_doorstate', 'Locked'], ['state/laundrycare_washer_option_processphase', 'Rinsing']] as [$k, $v]) {
    sende($w, 'homeconnect/washer/' . $k, $v);
}
HCMQTT_Settle($idW);
pruefe('Waschmaschine läuft', [$w->Wert('State'), $w->Wert('Remaining'), $w->Wert('Progress'), $w->Wert('Program'), $w->Wert('Phase'), $w->Wert('Door')], [2, 3600, 40, 'Baumwolle', 'Spülen', 2]);
pruefe('im Lauf: Ende aus der Restzeit, Timer aus', [$w->Wert('End'), $w->TimerMs('Settle')], ['19:37', 0]);
$w->PufferLeeren();
IPS_ApplyChanges($idW);
pruefe('nach Neustart gleicher Stand', [$w->Wert('State'), $w->Wert('Remaining'), $w->Wert('Progress')], [2, 3600, 40]);
sende($w, 'homeconnect/washer/state/bsh_common_status_operationstate', 'Finished');
sende($w, 'homeconnect/washer/state/bsh_common_root_activeprogram', 'None');
sende($w, 'homeconnect/washer/state/bsh_common_status_doorstate', 'Closed');
HCMQTT_Settle($idW);
pruefe('fertig: Rest 0, 100 %, Programm bleibt', [$w->Wert('State'), $w->Wert('Finished'), $w->Wert('Remaining'), $w->Wert('Progress'), $w->Wert('Program')], [4, true, 0, 100, 'Baumwolle']);
pruefe('fertig: Ende leer', $w->Wert('End'), '');
$w->PufferLeeren();
IPS_ApplyChanges($idW);
pruefe('„Fertig“ übersteht Neustart', [$w->Wert('State'), $w->Wert('Finished')], [4, true]);

// ---------------------------------------------------------------- Programmnamen je Geräteart
sende($w, 'homeconnect/washer/state/bsh_common_status_doorstate', 'Open');
sende($w, 'homeconnect/washer/state/bsh_common_status_operationstate', 'Ready');
sende($w, 'homeconnect/washer/state/bsh_common_root_selectedprogram', 'NightWash');
HCMQTT_Settle($idW);
pruefe('NightWash an der Waschmaschine', $w->Wert('Program'), 'Nacht Waschen Mix');
[$idD, $d] = neu('dishwasher');
foreach ([['LWT', 'online'], ['state/dishcare_dishwasher_status_programphase', 'None'], ['state/bsh_common_setting_powerstate', 'On'], ['state/bsh_common_status_operationstate', 'Ready'], ['state/bsh_common_root_selectedprogram', 'NightWash']] as [$k, $v]) {
    sende($d, 'homeconnect/dishwasher/' . $k, $v);
}
HCMQTT_Settle($idD);
pruefe('NightWash am Geschirrspüler', $d->Wert('Program'), 'Flüster 50°');
sende($d, 'homeconnect/dishwasher/state/bsh_common_root_selectedprogram', 'Auto2');
HCMQTT_Settle($idD);
pruefe('Auto2 am Geschirrspüler', $d->Wert('Program'), 'Auto 45°-65°');
sende($d, 'homeconnect/dishwasher/state/bsh_common_root_selectedprogram', 'Unbekannt99');
HCMQTT_Settle($idD);
pruefe('unbekanntes Programm bleibt roh', $d->Wert('Program'), 'Unbekannt99');

// ---------------------------------------------------------------- Eigene Programmnamen
$form = json_decode(IPS_GetConfigurationForm($idD), true);
pruefe('Formular: Tabelle Programmnamen im Panel', [$form['elements'][3]['type'] ?? null, $form['elements'][3]['items'][1]['name'] ?? null], ['ExpansionPanel', 'Programs']);
$tabelle = array_column($form['elements'][3]['items'][1]['values'], 'Name', 'Key');
pruefe('Tabelle: mitgelieferter Name vorbelegt', $tabelle['Kurz60'] ?? null, 'Kurz 60°');
pruefe('Tabelle: gesehenes unbekanntes Programm mit Rohnamen', $tabelle['Unbekannt99'] ?? null, 'Unbekannt99');
$tabelle['Kurz60'] = 'Speed 60°';
$tabelle['Unbekannt99'] = 'Mein Programm';
$zeilenP = [];
foreach ($tabelle as $k => $nm) {
    $zeilenP[] = ['Key' => $k, 'Name' => $nm];
}
IPS_SetProperty($idD, 'Programs', json_encode($zeilenP));
IPS_ApplyChanges($idD);
pruefe('eigener Name für unbekanntes Programm', $d->Wert('Program'), 'Mein Programm');
sende($d, 'homeconnect/dishwasher/state/bsh_common_root_selectedprogram', 'Kurz60');
HCMQTT_Settle($idD);
pruefe('eigener Name ersetzt den mitgelieferten', $d->Wert('Program'), 'Speed 60°');
sende($d, 'homeconnect/dishwasher/state/bsh_common_root_selectedprogram', 'Eco50');
HCMQTT_Settle($idD);
pruefe('nicht geänderte Namen bleiben', $d->Wert('Program'), 'Eco 50°');
$tabelle = array_column(json_decode(IPS_GetConfigurationForm($idD), true)['elements'][3]['items'][1]['values'], 'Name', 'Key');
pruefe('Tabelle zeigt die eigenen Namen wieder an', [$tabelle['Kurz60'], $tabelle['Unbekannt99']], ['Speed 60°', 'Mein Programm']);

// ---------------------------------------------------------------- Auswahl im Formular
$form = json_decode(IPS_GetConfigurationForm($idW), true);
pruefe('Formular ist gültiges JSON mit Liste', $form['elements'][2]['type'] ?? null, 'List');
$zeilen = $form['elements'][2]['values'];
pruefe('Liste: 9 aufbereitete + 10 Rohwerte', count($zeilen), 19);
$wahl = [];
foreach ($zeilen as $z) {
    $wahl[] = ['Key' => $z['Key'], 'Active' => $z['Key'] === '@phase' ? false : ($z['Key'] === 'state/bsh_common_status_doorstate' ? true : $z['Active'])];
}
IPS_SetProperty($idW, 'Values', json_encode($wahl));
IPS_ApplyChanges($idW);
pruefe('abgewählt: Variable Phase gelöscht', $w->Wert('Phase'), null);
pruefe('angehakt: Rohwert-Variable angelegt und gefüllt', $w->Wert('S_bsh_common_status_doorstate'), 'Open');
$export = base64_decode(substr(HCMQTT_Export($idW), strlen('data:text/plain;base64,')));
pruefe('Export nennt die Geräteart', strpos($export, 'Geräteart: Waschmaschine') !== false, true);

sende($w, 'homeconnect/LWT', 'offline');
HCMQTT_Settle($idW);
pruefe('Bridge weg: nicht verbunden, aus', [$w->Wert('Connected'), $w->Wert('State'), $w->Wert('Finished')], [false, 0, false]);
pruefe('Rohwert-Variable behält ihren letzten Wert', $w->Wert('S_bsh_common_status_doorstate'), 'Open');
// Gerät ist aus: eine jetzt angehakte Variable bekommt trotzdem den letzten Wert, das Formular zeigt ihn
$wahl[] = ['Key' => 'state/laundrycare_washer_option_spinspeed', 'Active' => false];
IPS_SetProperty($idW, 'Values', json_encode($wahl));
IPS_ApplyChanges($idW);
pruefe('abgewählt: Drehzahl-Variable gelöscht', $w->Wert('S_laundrycare_washer_option_spinspeed'), null);
array_pop($wahl);
IPS_SetProperty($idW, 'Values', json_encode($wahl));
IPS_ApplyChanges($idW);
pruefe('Gerät aus: neu angehakte Variable mit letztem Wert gefüllt', $w->Wert('S_laundrycare_washer_option_spinspeed'), '1400 U/min');
pruefe('Gerät aus: Status bleibt Aus', [$w->Wert('Connected'), $w->Wert('State'), $w->Wert('Program')], [false, 0, '']);
$zeilen = array_column(json_decode(IPS_GetConfigurationForm($idW), true)['elements'][2]['values'], 'Value', 'Key');
pruefe('Gerät aus: Formular zeigt letzten Wert', $zeilen['state/laundrycare_washer_option_temperature'], 'GC60');
sende($w, 'homeconnect/LWT', 'online');
sende($w, 'homeconnect/washer/LWT', 'online');
sende($w, 'homeconnect/washer/state/bsh_common_status_operationstate', 'Ready');
HCMQTT_Settle($idW);
pruefe('wieder an: alte Werte zählen nicht für das Programm', [$w->Wert('State'), $w->Wert('Program'), $w->Wert('Remaining')], [1, '', 0]);

// ---------------------------------------------------------------- Konfigurator
$idK = IPS_CreateInstance('{1BD7A235-E3C1-4408-A2E4-01B627E72C01}');
$k = IPS\InstanceManager::getInstanceInterface($idK);
IPS_ApplyChanges($idK);
foreach (['homeconnect/washer/LWT' => true, 'homeconnect/washer/state/laundrycare_washer_option_spinspeed' => true, 'homeconnect/dryer/state/laundrycare_dryer_option_dryingtarget' => true, 'homeconnect/LWT' => false, 'homeconnect/oven/set' => true, 'other/x/state/y' => false] as $thema => $durch) {
    $json = paket($thema, 'x');
    $passt = preg_match('/^' . str_replace('/', '\/', $k->GetReceiveDataFilter()) . '$/', $json) === 1;
    pruefe('Konfigurator-Filter ' . $thema, $passt, $durch);
    if ($passt) {
        $k->ReceiveData($json);
    }
}
foreach (['washer', 'oven'] as $name) {                                 // echte Geräteinstanzen, wie sie der Konfigurator anlegt
    $idE = IPS_CreateInstance('{AA1C5142-B4AB-4202-A488-A8245CE48B19}');
    IPS_SetProperty($idE, 'Device', $name);
    IPS_ApplyChanges($idE);
}
$form = json_decode(IPS_GetConfigurationForm($idK), true);
$liste = [];
foreach ($form['actions'][0]['values'] as $z) {
    $liste[$z['address']] = [$z['name'], $z['instanceID'] > 0, isset($z['create'])];
}
ksort($liste);
pruefe('Konfigurator: Geräte, Art, vorhandene Instanzen', $liste, [
    'dryer'  => ['Trockner', false, true],
    'oven'   => ['oven', true, false],           // Instanz vorhanden, vom Konfigurator noch nicht gesehen
    'washer' => ['Waschmaschine', true, true],
]);

echo $fehler === 0 ? "\nAlles in Ordnung.\n" : "\n$fehler Fehler.\n";
exit($fehler === 0 ? 0 : 1);

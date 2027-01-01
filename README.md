# Symcon HomeConnect MQTT

Home-Connect-Geräte (Bosch, Siemens, Neff, Gaggenau) in IP-Symcon, **lokal und ohne Cloud**.

```
Hausgerät  ──(Heimnetz)──  hcpy im Docker-Container  ──(MQTT)──  IP-Symcon
```

Die Werte kommen direkt vom Gerät, sobald sie sich ändern. Die Cloud wird nur einmal gebraucht, um die Geräteschlüssel zu holen.

| Teil | Stand |
|---|---|
| [Docker-Container mit hcpy](docs/docker/README.md) | im Testbetrieb |
| Symcon-Modul (dieses Repository) | Version 0.9, Testversion, nur lesen |

Getestet mit vier Siemens-Geräten: Waschmaschine, Trockner, Geschirrspüler und Backofen. Andere Home-Connect-Geräte funktionieren mit ihren Rohwerten, siehe [Andere Geräte](#andere-geräte).

## Voraussetzungen

- IP-Symcon ab 8.0 (getestet mit 9.1) mit der Instanz „MQTT Server“
- der [hcpy-Container](docs/docker/README.md), der an diesen MQTT-Server meldet

## Installation

1. In Symcon die Instanz „Modules“ öffnen (unter „Kern Instanzen“), auf das Plus klicken und diese Adresse eintragen:
   `https://github.com/roe1974/Symcon-HomeConnect-MQTT`
2. Instanz hinzufügen: **Home Connect MQTT Konfigurator**. Er hängt sich an den MQTT-Server.
3. Im Konfigurator erscheinen die Geräte, die hcpy meldet. Gerät auswählen und „Erstellen“.
4. Den hcpy-Container einmal neu starten (`docker restart hcpy`). hcpy schickt sonst nur Änderungen, nach dem Neustart kommen alle Werte einmal komplett.

Fehlt ein Gerät im Konfigurator: Es erscheint erst, wenn eine Meldung von ihm ankommt. Waschmaschine und Trockner melden sich nur, wenn sie eingeschaltet sind.

Aktualisieren: in der Instanz „Modules“ auf „Auf Aktualisierung prüfen“ und dann beim Modul auf den Update-Knopf.

## Das Gerät in Symcon

Jedes Gerät ist eine Instanz. Im Formular steht eine Liste aller Werte, die das Gerät je gemeldet hat. Für jeden angehakten Wert gibt es eine Variable. So bleibt die Zahl der Variablen klein.

### Aufbereitete Werte

Die Rohwerte der Geräte bleiben am Programmende oft stehen (zum Beispiel Restzeit 1 Minute und 97 %) und „fertig“ wird je Gerät anders gemeldet. Das Modul rechnet daraus Werte, die für alle Geräte gleich funktionieren:

| Variable | Ident | Inhalt |
|---|---|---|
| Verbunden | `Connected` | Gerät ist eingeschaltet und für hcpy erreichbar |
| Status | `State` | 0 Aus, 1 Bereit, 2 Läuft, 3 Pause, 4 Fertig, 5 Startzeit vorgewählt, 6 Eingriff nötig, 7 Fehler, 8 Abbruch |
| Fertig | `Finished` | wird beim Programmende gesetzt und bleibt, bis die Tür aufgeht, ein neues Programm startet oder das Gerät nicht mehr verbunden ist |
| Restzeit | `Remaining` | Sekunden. Vor dem Start die geplante Dauer des gewählten Programms (Waschmaschine, Trockner), sonst 0 |
| Ende | `End` | voraussichtliches Ende als Uhrzeit (Text, z. B. `19:45`), aus der Uhr von Symcon gerechnet. Vor dem Start: das Ende, wenn jetzt gestartet würde. Leer, wenn es keines gibt |
| Fortschritt | `Progress` | 0 bis 100 %, bei „Fertig“ fest 100 |
| Programm | `Program` | laufendes oder gewähltes Programm |
| Phase | `Phase` | Programmabschnitt (z. B. Spülen, Schranktrocken), nur während des Laufs |
| Tür | `Door` | 0 geschlossen, 1 offen, 2 verriegelt |
| Temperatur | `Temperature` | nur Backofen, 0 wenn er aus ist |

Die aufbereiteten Werte werden etwa 2 Sekunden nach einer Meldung neu gerechnet, weil manche Geräte einen Wert doppelt schicken: erst den alten, dann den richtigen.

### Rohwerte und Ereignisse

Alle anderen Zeilen der Liste sind Werte, wie das Gerät sie meldet. Einige sinnvolle sind vorausgewählt (z. B. Solltemperatur und Küchenwecker beim Backofen, Temperatur und Drehzahl bei der Waschmaschine).

Zeiten in Sekunden (Laufzeit, Küchenwecker, geplante Dauer) werden als Dauer angezeigt, der Wert der Variable bleibt in Sekunden. Gewählte Optionen zeigt das Modul lesbar: `60 °C` statt `GC60`, `1400 U/min` statt `RPM1400`. Werte mit „(roh)“ im Namen bleiben so, wie das Gerät sie meldet.

Ereignisse (Art „Ereignis“) sind Ein/Aus-Variablen. Manche stehen am Gerät nur wenige Sekunden an, etwa „Küchenwecker abgelaufen“. Damit man sie sieht, bleibt die Variable mindestens 60 Sekunden ein (einstellbar, 0 schaltet das ab).

### Programmnamen

Wie ein Programm heißt, hängt von Marke und Modell ab. Dasselbe Programm `Kurz60` heißt am einen Geschirrspüler „Kurz 60°“, am anderen „Speed 60°“. Deshalb hat jede Instanz im Formular die Tabelle **Programmnamen**:

- Sie ist mit den Namen aus [libs/names.json](libs/names.json) vorbelegt. Die stammen von Siemens-Geräten.
- Jedes Programm, das am Gerät einmal gewählt wurde, erscheint dort von selbst, notfalls mit dem Rohnamen.
- In der Spalte „Name“ trägst du ein, was auf deinem Gerät steht. Nach dem Übernehmen zeigt die Variable „Programm“ diesen Namen.

Phasen zeigt das Modul auf Deutsch, soweit sie in `libs/names.json` stehen.

## Gut zu wissen

- **Ausgeschaltete Geräte:** Waschmaschine und Trockner sind ausgeschaltet nicht erreichbar, „Verbunden“ ist dann aus und „Status“ steht auf Aus. Rohwert-Variablen behalten dabei ihren letzten Wert.
- **hcpy schickt nur Änderungen.** Ändert sich ein Wert, während Symcon gerade nicht läuft, kommt er erst bei der nächsten Änderung wieder. Nach einem längeren Ausfall hilft `docker restart hcpy`.
- **Neustart von Symcon:** Das Modul sichert den letzten Stand und „Fertig“ und rechnet danach damit weiter.
- **Geschirrspüler:** Er schaltet sich kurz nach dem Ende selbst aus. „Status“ bleibt trotzdem auf Fertig, bis die Tür aufgeht.
- **Trockner:** Er meldet kein „Finished“, sondern geht in den Knitterschutz. Das Modul zeigt dann Fertig und als Phase „Knitterschutz“.
- **Backofen ohne eingestellte Dauer:** Es gibt keine Restzeit und kein Ende.
- **Nur lesen:** Diese Version schickt nichts an die Geräte. Steuern ist für später geplant.

Nicht getestet: Backofen mit eingestellter Dauer, Startzeitvorwahl, Trockner nach Ablauf des Knitterschutzes bei geschlossener Tür, Betrieb am „MQTT Client“ statt am „MQTT Server“.

## Andere Geräte

Die Geräteart erkennt das Modul an den Namen der Werte, nicht am Gerätenamen. Ein unbekanntes Gerät funktioniert sofort mit seinen Rohwerten. Status, Restzeit, Fortschritt und Programm passen meist auch, weil alle Home-Connect-Geräte dafür dieselben Werte benutzen.

Stimmt etwas nicht oder fehlen deutsche Namen: in der Instanz „Anonymen Export herunterladen“ und die Datei in einem [Issue](https://github.com/roe1974/Symcon-HomeConnect-MQTT/issues) anhängen. Der Export enthält die Namen der Werte und ihren aktuellen Stand, keine Adressen, Schlüssel oder Zugangsdaten. Bitte vorher einmal durchlesen.

## Tests

`tests/check.php` prüft beide Module, `tests/replay.php` spielt eine Mitschrift echter MQTT-Meldungen durch das Gerätemodul. Beide brauchen PHP und die [SymconStubs](https://github.com/symcon/SymconStubs):

```bash
php tests/check.php /pfad/zu/SymconStubs
```

## Hinweise

- `config.ini` und `devices*.json` enthalten Zugangsdaten und Geräteschlüssel. Nie veröffentlichen.
- Privates Projekt ohne Verbindung zu BSH Hausgeräte, Home Connect oder der Symcon GmbH. Benutzung auf eigene Gefahr.
- Die Verbindung zu den Geräten stellt [hcpy](https://github.com/hcpy2-0/hcpy) her (MIT-Lizenz, ursprünglich von [osresearch](https://github.com/osresearch/hcpy)). hcpy bezeichnet sich selbst als Beta.

## Versionen

| Version | Änderung |
|---|---|
| 0.9 (Build 9) | Eigene Programmnamen je Gerät: Tabelle „Programmnamen“ im Formular, vorbelegt aus der mitgelieferten Liste. Docker-Anleitung: Hinweis zum übrig bleibenden Basis-Image. |
| 0.9 (Build 8) | Weitere deutsche Namen (Pumpenfehler, Türfehler, Gerätedaten …). „Maschinenpflege fällig“ und „Trommelreinigung fällig“ sind vorausgewählt. Eine neu angehakte Variable wird auch dann gefüllt, wenn das Gerät gerade aus ist; das Formular zeigt dann die letzten Werte. |
| 0.9 (Build 7) | Deutsche Programmnamen für Waschmaschine, Trockner, Geschirrspüler und Backofen (Siemens), je Geräteart getrennt. |
| 0.9 (Build 6) | Zeiten wie Laufzeit und Küchenwecker werden als Dauer angezeigt, die Solltemperatur mit °C. Die Laufzeit steht auf 0, wenn das Gerät aus ist. |
| 0.9 (Build 5) | Restzeit und Ende zeigen vor dem Start die Vorschau aus der geplanten Dauer. „Ende“ ist jetzt eine Uhrzeit als Text statt eines Zeitstempels (die Variable wird neu angelegt). Optionswerte lesbar (`60 °C`, `1400 U/min`). Doppelte Positionen bei neuen Variablen behoben. |
| 0.9 (Build 4) | Formulare blieben in deutscher Konsole englisch. `locale.json` enthält jetzt auch eine deutsche Tabelle. Die Module heißen jetzt „Home Connect MQTT …“ mit Leerzeichen, wie das Cloud-Modul. |
| 0.9 (Build 3) | Formulare erschienen auf Servern mit englischer Spracheinstellung englisch. Das Modul übersetzt jetzt nicht mehr selbst: Formulare übersetzt die Konsole, Variablen-, Programm- und Phasennamen sind fest deutsch. |
| 0.9 (Build 2) | In „Instanz hinzufügen“ heißen die Module „Home Connect MQTT Konfigurator“ und „Home Connect MQTT Gerät“; doppelte Einträge entfernt. |
| 0.9 (Build 1) | Erste Testversion: Konfigurator und Gerät, nur lesen. Docker-Anleitung nach `docs/docker` verschoben und um das Kapitel „Gerät antwortet nur dem Router“ und die Fehlersuche erweitert. |

## Lizenz

[MIT](LICENSE)

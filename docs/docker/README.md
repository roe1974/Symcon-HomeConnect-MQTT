# hcpy im Docker-Container

[hcpy](https://github.com/hcpy2-0/hcpy) verbindet sich im Heimnetz direkt mit den Home-Connect-Geräten und schickt deren Werte an einen MQTT-Server. Die Cloud wird nur einmal gebraucht, um die Geräteschlüssel zu holen.

hcpy ist ein eigenständiges Projekt (MIT-Lizenz) und bezeichnet sich selbst als Beta. Es ist hier nicht enthalten: Das `Dockerfile` lädt beim Bauen eine feste Fassung.

## Voraussetzungen

- Docker mit Compose auf einem Rechner, der dauernd läuft (z. B. NAS)
- MQTT-Server, z. B. die Instanz „MQTT Server“ in Symcon
- Geräte in der Home-Connect-App eingerichtet und im Router mit **fester IP-Adresse**
- für den ersten Schritt ein Computer mit Python 3, Git und Chrome, Edge oder Brave

## 1. Geräteschlüssel holen (am Computer)

```bash
git clone https://github.com/hcpy2-0/hcpy
cd hcpy
git checkout 55fd8ca
mkdir -p config
python3 -m venv venv
venv/bin/pip install requests pycryptodome lxml websocket-client
venv/bin/python hc-login.py config/devices.json --browser 2>&1 | grep -E "Discovered|Success|unable|Error|No Chrome|Could not|not completed|Bad code"
chmod 600 config/devices.json
```

Es öffnet sich ein Browserfenster: mit dem Home-Connect-Konto anmelden. Bis dahin bleibt das Terminal leer. Am Ende steht je Gerät eine Zeile `Discovered device` und `Success`.

> **Geheim halten:** `devices.json` enthält die Schlüssel der Geräte. Den `grep`-Teil nicht weglassen, sonst zeigt das Terminal auch den Zugangstoken an.

## 2. Konfiguration erzeugen (am Computer)

Den Ordner `docs/docker` aus diesem Repository herunterladen, `devices.json` dort nach `config/` kopieren und im Ordner starten:

```bash
python3 einrichten.py
```

Das Skript fragt MQTT-Zugang und IP-Adressen ab, prüft die MQTT-Anmeldung und schreibt `config/config.ini` und `config/devices-lokal.json`. Liegt der Datenordner woanders: `HCPY_CONFIG=/pfad/zum/config python3 einrichten.py`.

Der Gerätename (`washer`, `dryer`, `oven`, `dishwasher` …) kommt von Home Connect und steht später im MQTT-Thema. Zwei Geräte gleicher Art bekommen eine Nummer angehängt.

## 3. Erreichbarkeit prüfen (am Docker-Rechner)

Das Skript nennt am Ende Adresse und Port jedes Geräts. Diese vom **Docker-Rechner** aus testen, die Geräte müssen eingeschaltet sein:

```bash
timeout 10 bash -c "</dev/tcp/192.168.1.50/80" && echo offen || echo keine Verbindung
```

Antwortet ein Gerät nicht, siehe [Gerät antwortet nur dem Router](#gerät-antwortet-nur-dem-router).

## 4. Container starten (am Docker-Rechner)

Den Ordner samt `config` auf den Docker-Rechner kopieren, `devices.json` dabei weglassen (nur als Sicherung aufheben). Dann im Ordner:

```bash
docker compose up -d --build
```

**Anderer Datenordner (optional):** Standard ist der Ordner `config` neben `compose.yaml`. Soll er woanders liegen, `.env.example` nach `.env` kopieren und dort `HCPY_CONFIG=/absoluter/pfad` eintragen. Die `.env` gehört nicht zum Repository und bleibt bei Updates unberührt. Fehlt sie später, sucht Compose wieder neben `compose.yaml`.

**Rechte:** `config.ini` und `devices-lokal.json` enthalten Zugangsdaten und Geräteschlüssel. Sie sollten nur für den Besitzer lesbar sein (`chmod 600`), der Ordner `chmod 700`.

## 5. Prüfen

Nach etwa einer Minute:

```bash
docker exec hcpy python3 zeige.py
```

Jedes Gerät soll `online=online` zeigen. Das Protokoll gibt es mit `docker logs --tail 60 hcpy`. Namen wie `pumperror` oder `aquastopoccured` sind dort kein Fehler: hcpy meldet beim Verbinden einmal alle Ereignisse, die ein Gerät kennt.

## Gerät antwortet nur dem Router

Beobachtet bei einem Siemens-Backofen: Cloud und App funktionieren, der Router erreicht das Gerät, andere Rechner im selben Netz bekommen keine Antwort. Die Ursache ist nicht bekannt, ein Neustart des Geräts half nicht.

### Erkennen

1. Der Test aus Schritt 3 meldet vom Docker-Rechner aus `keine Verbindung`, obwohl das Gerät eingeschaltet ist und die IP-Adresse stimmt.
2. Derselbe Test von einem anderen Rechner im Heimnetz schlägt ebenfalls fehl.
3. Der Router selbst erreicht das Gerät. Bei MikroTik: `/ping 192.168.1.60 count=3`.

Treffen alle drei Punkte zu, antwortet das Gerät nur dem Router. Schlägt auch Punkt 3 fehl, ist es etwas anderes: falsche Adresse, Gerät aus oder nicht im WLAN.

### Beheben

Die Verbindung wird über den Router geführt, sodass das Gerät nur ihn sieht. Dazu bekommt das Gerät eine Ersatzadresse, die der Router umschreibt. Beispiel für MikroTik RouterOS:

| Beispielwert | Bedeutung |
|---|---|
| `192.168.1.1` | Router |
| `192.168.1.10` | Docker-Rechner |
| `192.168.1.60` | Gerät |
| `192.168.250.60` | frei gewählte Ersatzadresse aus einem Netz, das sonst nirgends vorkommt |

Die beiden Befehle einzeln einfügen:

```
/ip firewall nat add chain=dstnat action=dst-nat protocol=tcp src-address=192.168.1.10 dst-address=192.168.250.60 dst-port=443 to-addresses=192.168.1.60 to-ports=443 comment="hcpy"
```

```
/ip firewall nat add chain=srcnat action=src-nat protocol=tcp src-address=192.168.1.10 dst-address=192.168.1.60 dst-port=443 to-addresses=192.168.1.1 comment="hcpy"
```

Die erste Regel leitet die Ersatzadresse zum Gerät um. Die zweite setzt den Router als Absender ein, damit das Gerät ihm antwortet.

- In `einrichten.py` die **Ersatzadresse** eintragen, nicht die echte.
- Bei Geräten mit Port 80 den Port in beiden Regeln anpassen. Welcher Port gilt, zeigt `einrichten.py` am Ende.
- Der Router muss das Standard-Gateway des Docker-Rechners sein, sonst kommt die Ersatzadresse nicht bei ihm an.
- Gibt es schon eine `srcnat`-Regel, die auch Verkehr innerhalb des Heimnetzes trifft, muss die neue Regel davor stehen.

Andere Router brauchen dieselben zwei Dinge: eine Weiterleitung der Ersatzadresse zum Gerät (DNAT) und das Ersetzen des Absenders durch den Router (SNAT oder Masquerade) für diese Verbindung.

### Prüfen

Den Test aus Schritt 3 mit der Ersatzadresse wiederholen:

```bash
timeout 10 bash -c "</dev/tcp/192.168.250.60/443" && echo offen || echo keine Verbindung
```

Am Router zeigen die Zähler, ob die Regeln greifen:

```
/ip firewall nat print stats where comment="hcpy"
```

Bei jedem Verbindungsaufbau zählen beide Regeln hoch.

### Entfernen

```
/ip firewall nat remove [find comment="hcpy"]
```

## Wenn etwas nicht geht

| Anzeichen | Ursache und Abhilfe |
|---|---|
| `zeige.py` zeigt `online=offline` | Das Gerät ist aus. Waschmaschine und Trockner sind ausgeschaltet nicht erreichbar, das ist normal. Sonst IP-Adresse und Schritt 3 prüfen. |
| Container läuft, aber kein Gerät erscheint | Der Datenordner ist leer oder falsch. Fehlt die `.env`, nimmt Compose den Ordner `config` neben `compose.yaml` und legt ihn leer an. |
| `Permission denied` beim Kopieren oder Starten (Synology) | Die Ordner unter `/volume1/docker` gehören oft `root`. Als `root` arbeiten (`sudo -i`) oder den Ordner dem eigenen Benutzer geben. |
| Protokoll zeigt `unauthorized` | MQTT-Benutzer oder Passwort stimmen nicht. `einrichten.py` erneut ausführen. |
| Ein Gerät verbindet sich, meldet aber nichts mehr | Container neu starten: `docker restart hcpy`. Danach schickt hcpy alle Werte einmal komplett. |
| Gerät nach Router-Tausch oder neuer IP-Adresse weg | `einrichten.py` mit der neuen Adresse ausführen, Dateien kopieren, `docker restart hcpy`. |

## Aktualisieren

Basis-Image und Pakete:

```bash
docker compose build --pull --no-cache
docker compose up -d
```

Das Image wird lokal gebaut, Container-Verwaltungen zeigen dafür keine Updates an.

Nach jedem Bau bleibt das Basis-Image `python:3.13-slim` in der Image-Liste stehen. Es wird nur zum Bauen gebraucht und kann weg:

```bash
docker rmi python:3.13-slim
```

Der laufende Container ist davon nicht betroffen, sein Image enthält alles Nötige selbst.

Das Image-Tag nennt die hcpy-Fassung (`hcpy-bridge:55fd8ca`), so ist immer sichtbar, was läuft.

Eine neuere hcpy-Fassung nur bewusst einstellen, die MQTT-Themen können sich ändern: `HCPY_COMMIT` im `Dockerfile` ändern und das Image-Tag in `compose.yaml` (`hcpy-bridge:<Stand>`) anpassen, dann `docker compose up -d --build`.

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

Den Ordner `docker` aus diesem Repository herunterladen, `devices.json` nach `docker/config/` kopieren und im Ordner `docker` starten:

```bash
python3 einrichten.py
```

Das Skript fragt MQTT-Zugang und IP-Adressen ab, prüft die MQTT-Anmeldung und schreibt `config/config.ini` und `config/devices-lokal.json`.

## 3. Erreichbarkeit prüfen (am Docker-Rechner)

Das Skript nennt am Ende Adresse und Port jedes Geräts. Diese vom **Docker-Rechner** aus testen, die Geräte müssen eingeschaltet sein:

```bash
timeout 10 bash -c "</dev/tcp/192.168.1.50/80" && echo offen || echo keine Verbindung
```

Antwortet ein Gerät nicht, siehe [Gerät antwortet nur dem Router](#gerät-antwortet-nur-dem-router).

## 4. Container starten (am Docker-Rechner)

Den Ordner `docker` samt `config` auf den Docker-Rechner kopieren, `devices.json` dabei weglassen (nur als Sicherung aufheben). Dann im Ordner:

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

Beobachtet bei einem Siemens-Backofen: Cloud und App funktionieren, der Router erreicht das Gerät, andere Rechner im selben Netz bekommen keine Antwort. Die Ursache ist nicht bekannt, ein Neustart half nicht.

Abhilfe ist, die Verbindung über den Router zu führen, sodass das Gerät nur ihn sieht. Beispiel für MikroTik RouterOS:

| Beispielwert | Bedeutung |
|---|---|
| `192.168.1.1` | Router |
| `192.168.1.10` | Docker-Rechner |
| `192.168.1.60` | Gerät |
| `192.168.250.60` | frei gewählte Ersatzadresse aus einem Netz, das sonst nirgends vorkommt |

```
/ip firewall nat add chain=dstnat action=dst-nat protocol=tcp src-address=192.168.1.10 dst-address=192.168.250.60 dst-port=443 to-addresses=192.168.1.60 to-ports=443 comment="hcpy"
/ip firewall nat add chain=srcnat action=src-nat protocol=tcp src-address=192.168.1.10 dst-address=192.168.1.60 dst-port=443 to-addresses=192.168.1.1 comment="hcpy"
```

In `einrichten.py` dann die Ersatzadresse eintragen. Bei Geräten mit Port 80 den Port in beiden Regeln anpassen. Der Router muss das Standard-Gateway des Docker-Rechners sein.

## Aktualisieren

Basis-Image und Pakete:

```bash
docker compose build --pull --no-cache
docker compose up -d
```

Das Image wird lokal gebaut, Container-Verwaltungen zeigen dafür keine Updates an.

Eine neuere hcpy-Fassung nur bewusst einstellen, die MQTT-Themen können sich ändern: `HCPY_COMMIT` im `Dockerfile` ändern und das Image-Tag in `compose.yaml` (`hcpy-bridge:<Stand>`) anpassen, dann `docker compose up -d --build`.

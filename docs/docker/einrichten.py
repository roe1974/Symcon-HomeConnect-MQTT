"""Erzeugt config/config.ini und config/devices-lokal.json für hcpy.

Benötigt config/devices.json (von hc-login.py) und nur die Python-Standardbibliothek.
Liegt der Datenordner woanders, vorher HCPY_CONFIG setzen (wie in der .env):
    HCPY_CONFIG=/pfad/zum/config python3 einrichten.py
"""
import getpass
import ipaddress
import json
import os
import socket
import struct

ORDNER = os.environ.get("HCPY_CONFIG") or "config"
ORIGINAL, GERAETE, INI = (os.path.join(ORDNER, n) for n in ("devices.json", "devices-lokal.json", "config.ini"))


def schreiben(pfad, inhalt):
    """Datei anlegen, die nur der eigene Benutzer lesen darf."""
    fd = os.open(pfad, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w", encoding="utf-8") as f:
        f.write(inhalt)
    os.chmod(pfad, 0o600)


def mqtt_pruefen(host, port, user, pw):
    """MQTT-Anmeldung testen (MQTT 3.1.1), ohne zusätzliche Pakete."""
    def s(t):
        b = t.encode()
        return struct.pack(">H", len(b)) + b
    flags = 2 | (0x80 if user else 0) | (0x40 if user and pw else 0)
    body = s("MQTT") + bytes([4, flags]) + struct.pack(">H", 30) + s("hcpy-test")
    if user:
        body += s(user) + (s(pw) if pw else b"")
    n, laenge = len(body), b""
    while True:
        n, r = divmod(n, 128)
        laenge += bytes([r | (128 if n else 0)])
        if not n:
            break
    with socket.create_connection((host, port), 5) as c:
        c.sendall(b"\x10" + laenge + body)
        a = c.recv(4)
    if len(a) != 4 or a[0] != 0x20:
        raise SystemExit("MQTT: unerwartete Antwort - stimmen Adresse und Port?")
    if a[3]:
        raise SystemExit("MQTT: Anmeldung abgelehnt (Code %d)" % a[3])


if not os.path.exists(ORIGINAL):
    raise SystemExit(ORIGINAL + " fehlt - bitte zuerst hc-login.py ausführen")
with open(ORIGINAL, encoding="utf-8") as f:
    alle = json.load(f)

print("MQTT-Server (in Symcon: Instanz MQTT Server)")
host = input("  IP-Adresse: ").strip()
port = int(input("  Port [1883]: ").strip() or 1883)
user = input("  Benutzer (leer = keiner): ").strip()
pw = getpass.getpass("  Passwort (unsichtbar): ") if user else ""
try:
    mqtt_pruefen(host, port, user, pw)
except OSError as e:
    raise SystemExit("MQTT: nicht erreichbar (%s)" % e)
print("  Anmeldung OK\n")

print("Feste IP-Adresse je Gerät (leer = Gerät auslassen)")
liste, namen = [], {}
for g in alle:
    if "key" not in g or "features" not in g:
        print("  %s: Daten unvollständig, übersprungen" % g.get("name", "?"))
        continue
    # Zwei Geräte gleicher Art brauchen verschiedene Namen, sonst teilen sie sich die MQTT-Themen
    namen[g["name"]] = namen.get(g["name"], 0) + 1
    if namen[g["name"]] > 1:
        g["name"] += str(namen[g["name"]])
    while True:
        text = input("  %s (%s): " % (g["name"], g["host"])).strip()
        if not text:
            break
        try:
            ip = str(ipaddress.ip_address(text))
        except ValueError:
            print("    keine gültige IP-Adresse")
            continue
        if any(x["host"] == ip for x in liste):
            print("    schon vergeben")
            continue
        g["host"] = ip
        liste.append(g)
        break
if not liste:
    raise SystemExit("Kein Gerät eingetragen, nichts geschrieben")

z = {"devices_file": "./config/devices-lokal.json",     # Pfad im Container
     "mqtt_host": host, "mqtt_port": port,
     "mqtt_prefix": "homeconnect/", "mqtt_clientname": "hcpy"}
if user:
    z.update(mqtt_username=user, mqtt_password=pw)
schreiben(INI, "".join("%s = %r\n" % kv for kv in z.items()))
schreiben(GERAETE, json.dumps(liste, indent=4))

print("\nGeschrieben: %s und %s" % (INI, GERAETE))
print("\nPorts, die der Docker-Rechner erreichen muss:")
for g in liste:
    print("  %-14s %s:%d" % (g["name"], g["host"], 80 if "iv" in g else 443))

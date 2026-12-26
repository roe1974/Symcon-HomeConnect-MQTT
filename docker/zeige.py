"""Zeigt die wichtigsten Werte aller Geräte an, die gerade im MQTT-Server stehen. Liest nur."""
import time

import paho.mqtt.client as mqtt
from configobj import ConfigObj

FELDER = ("operationstate", "doorstate", "powerstate", "selectedprogram", "activeprogram",
          "remainingprogramtime", "programprogress")
c = ConfigObj("/app/config/config.ini", unrepr=True)
praefix = c["mqtt_prefix"]
werte = {}


def verbunden(m, _daten, _flags, rc):
    print("Verbindung:", "OK" if rc == 0 else "Fehler %s" % rc)
    m.subscribe(praefix + "#")


def empfangen(_m, _daten, n):
    geraet, _, thema = n.topic[len(praefix):].partition("/")
    if thema:
        werte.setdefault(geraet, {})[thema] = n.payload.decode(errors="replace")


m = mqtt.Client("hcpy-anzeige")
if "mqtt_username" in c:
    m.username_pw_set(c["mqtt_username"], c.get("mqtt_password"))
m.on_connect, m.on_message = verbunden, empfangen
m.connect(c["mqtt_host"], c["mqtt_port"])
m.loop_start()
time.sleep(8)
m.loop_stop()

if not werte:
    print("Keine Werte gefunden.")
for geraet, w in sorted(werte.items()):
    print("\n%s: online=%s, %d Themen" % (geraet, w.get("LWT", "?"), len(w)))
    for thema in sorted(w):
        if thema.startswith("state/") and thema.rsplit("_", 1)[-1] in FELDER:
            print("  %-52s %s" % (thema[6:], w[thema]))

# Symcon HomeConnect MQTT

Home-Connect-Geräte (Bosch, Siemens, Neff, Gaggenau) in IP-Symcon, **lokal und ohne Cloud**.

> **In Arbeit.** Die Docker-Anleitung ist fertig zum Testen, das Symcon-Modul entsteht noch.

```
Hausgerät  ──(Heimnetz)──  hcpy im Docker-Container  ──(MQTT)──  IP-Symcon
```

| Teil | Stand |
|---|---|
| [Docker-Container mit hcpy](docker/README.md) | im Testbetrieb |
| Symcon-Modul | geplant |

Getestet bisher mit vier Siemens-Geräten: Waschmaschine, Trockner, Geschirrspüler und Backofen.

## Hinweise

- `config.ini` und `devices*.json` enthalten Zugangsdaten und Geräteschlüssel. Nie veröffentlichen.
- Privates Projekt ohne Verbindung zu BSH Hausgeräte, Home Connect oder der Symcon GmbH. Benutzung auf eigene Gefahr.
- Die Verbindung zu den Geräten stellt [hcpy](https://github.com/hcpy2-0/hcpy) her (MIT-Lizenz, ursprünglich von [osresearch](https://github.com/osresearch/hcpy)).

## Lizenz

[MIT](LICENSE)

# Symcon HomeConnect MQTT

Home Connect appliances (Bosch, Siemens, Neff, Gaggenau) in IP-Symcon, **local and without the cloud**.

```
appliance  ──(home network)──  hcpy in a Docker container  ──(MQTT)──  IP-Symcon
```

The full documentation is in German: [README.md](README.md). Short version:

1. Set up the [hcpy container](docs/docker/README.md) (German) so that it reports to the "MQTT Server" instance of IP-Symcon.
2. In IP-Symcon open the core instance "Modules", click the plus and add `https://github.com/roe1974/Symcon-HomeConnect-MQTT`.
3. Add the instance **Home Connect MQTT Konfigurator**, select the appliances it lists and create them.
4. Restart the hcpy container once (`docker restart hcpy`). hcpy only sends changes; after a restart it sends every value once.

Each appliance is one instance. Its form lists every value the appliance has reported; each checked value gets a variable. In addition the module provides prepared values that behave the same for all appliances: `Connected`, `State` (0 off, 1 ready, 2 running, 3 paused, 4 finished, 5 delayed start, 6 action required, 7 error, 8 aborting), `Finished`, `Remaining` (seconds), `End` (time of day as text), `Progress`, `Program`, `Phase`, `Door` (0 closed, 1 open, 2 locked) and, for ovens, `Temperature`.

The configuration forms are available in English; names of variables, programs and phases are German for now.

Version 0.9 is a test version and read-only. Tested with four Siemens appliances: washing machine, dryer, dishwasher and oven. Requires IP-Symcon 8.0 or newer.

Private project, not affiliated with BSH Hausgeräte, Home Connect or Symcon GmbH. Use at your own risk. The connection to the appliances is made by [hcpy](https://github.com/hcpy2-0/hcpy) (MIT licence).

[MIT](LICENSE)

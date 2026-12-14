# HA S3 sleep

An Unraid 7.4+ plugin that suspends the server to S3 when Home Assistant publishes an MQTT command. It arms Wake-on-LAN first, optionally stops VMs and Docker containers around the sleep, and restores them after wake.

## Requirements

- **Unraid 7.4.0 or newer** — the plugin refuses to install on older releases.
- A kernel sleep state of `mem` (`cat /sys/power/state`).
- At least one physical NIC whose driver supports Wake-on-LAN magic packets.
- An MQTT broker reachable while the server is asleep. **Do not run the broker in a VM or container that this plugin stops.** See [Home Assistant integration](docs/home-assistant.md).

The runtime is the stock PHP 8.4 CLI. The MQTT client is vendored; no Python, Composer, pip or network access is needed at install or runtime.

## Install

See the full [deployment procedure](docs/deployment.md) for release publication, BIOS checks, verification and rollback.

1. In Unraid, go to **Plugins → Install Plugin**.
2. Paste `https://raw.githubusercontent.com/turbatus/ha-s3-sleep/main/ha-s3-sleep.plg`.
3. Open **Settings → HA S3 sleep** (icon: crescent moon).
4. Set the MQTT broker host, port, credentials and TLS options. Leave the topic prefix at `unraid/<hostname>` unless you need something else.
5. Click **Test MQTT**, then **Apply**. The daemon restarts automatically.
6. In Home Assistant, accept the discovered device **HA S3 sleep**. The Sleep button publishes `PRESS` to `<prefix>/sleep/set`.

Optional HTTP control is off by default. When enabled, a bearer token is generated on first save and hidden in the settings page; use **Reveal token** or **Rotate HTTP token** to see it. Only `POST /sleep` and `GET /status` exist.

## What happens on a sleep request

1. A 10 second configurable delay gives you time to cancel.
2. Configurable pre-checks: parity/sync activity, mover, heavy disk writes. Each can refuse, wait, or be force-overridden per check.
3. VMs are paused/shutdown/managed-saved, then containers are stopped in reverse start order (both disabled by default).
4. Filesystems are flushed and disks are given time to spin down.
5. `ethtool -s <iface> wol g` is applied and verified on selected interfaces.
6. `mem` is written to `/sys/power/state`; the same call returns on wake.
7. WoL is re-applied, the network is given time to return, and workloads are restored in the original order.

Any failure before suspend rolls back what was stopped. A crash leaves a record in `/var/local/ha-s3-sleep/workloads.json`, restored on the next daemon start. This record cannot survive a power loss while suspended: a host that loses power must be restored manually.

## Gigabyte B550 note

On Gigabyte B550 boards such as the B550I AORUS PRO AX, S3 can wedge the firmware because the AMD GPP PCIe bridges (`1022:1483`, normally `0000:00:01.1` and `0000:00:03.1`) are left wake-enabled. The plugin disables wake on those two bridges at daemon startup; it does not touch USB wake, the power button or NIC WoL. Keep the BIOS "Wake on LAN" option enabled and "ErP Ready" disabled if you want magic-packet wake.

If WoL still does not wake the host after S3, toggle the NIC with `ethtool -s eth0 wol d && ethtool -s eth0 wol g` and send the magic packet from another machine on the same Layer 2 network. The plugin now performs that toggle each time it arms WoL.

## Safe defaults

MQTT discovery on; HTTP off and bound to `127.0.0.1`; Unraid API off; VM/Docker handling off; array stop/start not implemented in v1; debug logging off; persistent log off; WoL armed and required.

## CLI

```
cli.php status                  JSON status, daemon processes and topics
cli.php interfaces              detected NICs, MACs and WoL support
cli.php test-wol [--apply]      probe or actually arm WoL
cli.php sleep [--force] [--dry-run]
cli.php test-cycle [--apply]    stop/restore without suspending
cli.php recover                 restore workloads left by an interrupted run
cli.php cancel                  clear a stale lock
cli.php config                  validate the saved configuration
cli.php mqtt-remove             remove HA discovery and retained availability
```

Set `HA_S3_SLEEP_DRY_RUN=1` in the daemon environment to make every transport dry-run by default. Dry runs never write to `/sys/power/state`, never call `ethtool -s`, and never mutate VMs or containers.

## Files

- Config: `/boot/config/plugins/ha-s3-sleep/ha-s3-sleep.cfg`
- Secrets: `/boot/config/plugins/ha-s3-sleep/secrets.cfg` (`0600`)
- Runtime state and workload record: `/var/local/ha-s3-sleep/`
- Locks and PID files: `/var/run/ha-s3-sleep/`
- RAM log: `/var/log/ha-s3-sleep.log`
- Optional persistent log: flash config directory, strictly capped

## Uninstall

Uninstall stops the daemon, removes HA discovery entities and the retained availability message, and removes the package, rc link and cron entry. Configuration is kept. Set `PURGE_ON_UNINSTALL='yes'` in the config first to delete the flash config directory too.

## Support and license

Support URL is a placeholder (`https://forums.unraid.net/topic/REPLACE-WITH-SUPPORT-THREAD/`) and must be replaced before submitting to Community Applications. Project: <https://github.com/turbatus/ha-s3-sleep>. Licensed under MIT; vendored library licences are in `src/vendor/LICENSES/`.

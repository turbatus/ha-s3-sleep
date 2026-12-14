# HA S3 sleep

An Unraid 7.4+ plugin that lets Home Assistant put the server to sleep to S3
(STR) and wake it again with Wake-on-LAN.

The plugin listens on MQTT (primary) and optionally HTTP for a sleep command,
runs configurable safety pre-checks, prepares Wake-on-LAN, optionally pauses or
stops VMs and Docker containers, suspends the host, and restores everything
after wake.

> **Status:** implementation in progress. No release yet. See `PLAN.md` for the
> design and the current TODO.

## Features

- MQTT command topic with Home Assistant MQTT Discovery (button, binary sensor,
  sensors) and retained availability/state.
- Optional token-protected HTTP API (`POST /sleep`, `GET /status`), bound to
  localhost by default.
- Wake-on-LAN setup and verification with `ethtool`, re-applied after resume.
  Physical interfaces are detected automatically; bridge and bond members are
  handled; MAC addresses are published to Home Assistant.
- Safety pre-checks: parity check / rebuild, mover, heavy disk writes.
  Each can refuse or wait, with an explicit force override.
- Optional VM handling (`pause`, `shutdown`, `hibernate`) and Docker handling
  (`stop`, `pause`) with state recording, ordering, timeouts and rollback.
  Only workload the plugin stopped is restored.
- Standard Unraid settings page under **Settings → Utilities**, CSRF-protected,
  with live VM/container/interface lists, connection tests, dry-run tests, a
  log viewer and a debug mode.
- Bash supervisor with crash restart, boot start, and a clean uninstall that
  removes retained discovery/availability topics.

## Requirements

- Unraid **7.4.0 or newer**.
- PHP 8.0+ CLI with `pcntl`, `posix`, `sockets`, `openssl` and `json`
  (stock Unraid 7.4 ships PHP 8.4 with all of them).
- `ethtool`, `hdparm`, `virsh`, `docker` (stock Unraid).
- Home Assistant with an MQTT broker for the primary transport.

The plugin has **no** Python, Composer, `pip` or network dependency at runtime.
The MQTT client libraries are vendored.

## Installation

1. Download the latest `ha-s3-sleep.plg` from
   [Releases](https://github.com/turbatus/ha-s3-sleep/releases).
2. In Unraid, open **Plugins → Install Plugin** and paste the URL of the `.plg`
   file (or the GitHub release asset URL).
3. Open **Settings → Utilities → HA S3 sleep** and configure MQTT, then enable
   the service.

Wake-on-LAN must be enabled in the BIOS/UEFI, and the NIC must keep power in
S3/S5 (disable ErP/EuP if WoL does not work). Some boards only wake from S5,
not S3, or vice versa.

## Safety

Suspending a server is disruptive. The plugin:

- refuses to sleep while a parity check, rebuild, or mover is running unless
  that check is explicitly forced;
- verifies `mem` is a supported `/sys/power/state` target before writing to it;
- verifies Wake-on-LAN is armed before suspending (configurable);
- records which VMs/containers it stopped and restores only those;
- rolls back by default if a stop step fails;
- supports a full dry run from the settings page.

The Unraid array is **not** stopped in v1. Array stop/start is planned for a
later release.

## Home Assistant

Example YAML for a dashboard button, an automation, `rest_command`, a
`wake_on_lan` switch and a ping sensor lives in
[`examples/home-assistant/`](examples/home-assistant/README.md).

With discovery enabled, the plugin creates a **Sleep** button and status
sensors under the Unraid device. Pressing the button publishes `PRESS` to
`<prefix>/sleep/set`.

## Troubleshooting

See [`docs/troubleshooting.md`](docs/troubleshooting.md) and the built-in log
viewer (enable debug logging for verbose output). A frequent cause of failed
wake-ups is BIOS WoL being disabled or the NIC losing power in S3.

## License

MIT. Vendored libraries retain their own MIT licenses; see
`src/vendor/LICENSES/`.

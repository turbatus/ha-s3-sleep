# HA S3 sleep — Implementation Plan

Unraid 7.4+ plugin: Home Assistant-triggered S3 sleep with Wake-on-LAN, an
optional HTTP transport, optional VM/Docker stop-and-restore, and a settings
page with debug logging.

- **Repo:** `turbatus/ha-s3-sleep`
- **Author:** `turbatus`
- **Plugin name:** `HA S3 sleep`
- **Slug:** `ha-s3-sleep`
- **Support URL:** `https://forums.unraid.net/topic/REPLACE-WITH-SUPPORT-THREAD/`
  (placeholder, replace before release)
- **License:** MIT (vendored dependencies keep their own MIT notices)
- **Version:** `2026.12.14` (initial)
- **Status:** finalized. Tests pass (156 passed, 697 assertions). Real S3 verified on Gigabyte B550I AORUS PRO AX after applying the GPP bridge quirk; wake-on-LAN verification is the last hardware check in `docs/manual-checklist.md`.

---

## 1. Locked decisions

| Topic | Decision |
|---|---|
| Target OS | Unraid **7.4+ only**. `.plg` declares `min="7.4.0"` and the installer refuses older versions. No 6.x / 7.0–7.3 code paths. |
| Runtime | **PHP 8.4 CLI** (stock on 7.4; confirmed 8.4.28). Requires PHP ≥ 8.0 plus `pcntl`, `posix`, `sockets`, `openssl`, `json`. **No Python.** |
| WebGUI | PHP 8.4 FPM. On Unraid the pool runs as **root** (`user = root`, `group = root` in `/etc/php-fpm.d/www.conf`), so the page can use the same privileged classes as the daemon. |
| System access | Local files and CLIs are authoritative. Optional **read-only** Unraid API (user-provided key) enriches status. All probing goes through one internal PHP layer. |
| MQTT | **Vendored `php-mqtt/client`** (MIT) plus `psr/log` and `myclabs/php-enum`. No Composer/pip/network at runtime, no `mosquitto_*` binaries, no passwords in `argv`. |
| HTTP | PHP built-in server (`php -S`) child. Default bind `127.0.0.1`. |
| Daemon | Bash supervisor (`scripts/ha-s3-sleep`) managing two independently enabled PHP children: MQTT and HTTP. One shared request handler with a single-flight lock. |
| Sleep engine | PHP CLI (`cli.php sleep` submits, `cli.php sequence` runs), detached via `setsid`. |
| Shell | `rc.ha-s3-sleep`, supervisor, CLI wrapper, `.plg` hooks, `build.sh`: `set -euo pipefail`, shellcheck-clean. |
| Array stop/start | **Out of scope for v1.** The array stays started. v1.1 will use the Unraid API `array.setState`. No `emcmd`/CSRF path. |
| Per-VM mode overrides | Deferred to v1.1. v1 uses one global VM mode + include/exclude. |
| Defaults | HTTP off, Unraid API off, VMs off, Docker off, debug off, persistent log off, WoL required before sleeping. |

---

## 2. Research findings

### 2.1 Target host readiness (actual 7.4.1 output)

| Check | Result |
|---|---|
| `python3` | **MISSING** — not used by this plugin |
| `php` | `/usr/bin/php`, **PHP 8.4.28 (cli)** |
| PHP modules | `bz2 Core ctype curl date dba dom fileinfo filter gd gettext gmp hash json libvirt libxml mbstring openssl pcntl pcre PDO posix random Reflection session SimpleXML sockets SPL sqlite3 standard zip zlib` |
| `ethtool` | `/usr/sbin/ethtool`, 7.2 |
| `virsh` | `/usr/bin/virsh`, 12.2.0 |
| `docker` | `/usr/bin/docker`, 29.8.2 |
| `hdparm` | `/usr/sbin/hdparm` |
| `mdcmd` | `/usr/local/sbin/mdcmd` |
| `curl` / `openssl` / `flock` / `setsid` / `logger` | present |
| `/etc/unraid-version` | `version="7.4.1"` |
| `/sys/power/state` | `freeze mem` → S3 supported |
| `/sys/power/mem_sleep` | `s2idle [deep]` → `deep` already selected |
| `unraid-api --version` | no output (CLI not on PATH), but `/graphql` answers `400` → API service is alive |
| PHP-FPM pool | Unraid ships `user = root`, `group = root` in `/etc/php-fpm.d/www.conf` |

Follow-up check on the host (one command):

```bash
grep -E '^\s*(user|group)\s*=' /etc/php-fpm.d/www.conf
```

If that ever shows a non-root user, the UI must route privileged actions
through the root daemon instead of calling the classes directly. The shipped
configuration is root, so the plan assumes direct access with strict
validation and CSRF.

### 2.2 Unraid 7.4 facts

- 7.4.0 shipped 2026-11-10; 7.4.1 on 2026-11-20. Slackware-based, PHP 8.4,
  kernel 6.18.x.
- Root filesystem is RAM. Plugins are reinstalled from
  `/boot/config/plugins/` on every boot. Persistent data belongs in
  `/boot/config/plugins/ha-s3-sleep/`.
- `/var/local` survives S3 sleep but **not** reboot. Good place for the
  sleep state file.
- `.plg` supports `min`/`max` version gating, `SHA256`, `Run` install hooks,
  `Method="remove"` hooks, and inline scripts.
- `.page` files use a `Menu=`/`Title=`/`Icon=` header, `---`, then PHP.
- CSRF token: `$var['csrf_token']` from `/var/local/emhttp/var.ini`;
  validate with `hash_equals` on every POST.
- Long-running processes must be detached (`setsid`) from install hooks or
  the Plugin Manager UI stalls.
- The `.plg` runs again at boot, which is the natural boot-start hook.

### 2.3 Stock tooling

| Tool | Use |
|---|---|
| PHP 8.4 CLI + FPM | daemon, transports, sequence, WebGUI |
| bash 5 / coreutils / util-linux | `rc`, supervisor, `flock`, `setsid` |
| ethtool | WoL set/verify, driver/MAC |
| hdparm | spindown / standby checks |
| docker CLI | container stop/start/pause |
| virsh + libvirt | pause/shutdown/manage-save |
| mdcmd | parity/resync status only (no array stop in v1) |
| curl | API test, HA examples |
| openssl | TLS diagnostics |
| logger | syslog |
| `jq` / `socat` / `mosquitto_*` | **not used** |

### 2.4 Dynamix S3 Sleep (reference)

The stock `s3_sleep` script:

- uses a lock file and a monitor loop,
- waits for array/disk/network inactivity,
- sets WoL with `ethtool -s <eth> wol <mode>`,
- suspends with `echo -n mem > /sys/power/state`,
- re-applies settings and runs post hooks after wake.

It does **not** stop VMs, containers, or the array. Trade-off:

- **Inactivity wait** is non-disruptive but can postpone sleep indefinitely.
- **Explicit stop/restore** is deterministic but invasive and needs recorded
  state, ordering, timeouts, and rollback.

HA S3 sleep adopts the pre-check, WoL, and suspend mechanics, and adds explicit
workload stop/restore with recorded state and rollback.

### 2.5 Local state sources (primary)

- Array state: `/var/local/emhttp/var.ini` (`mdState`, `fsState`).
- Parity/sync: `/proc/mdstat`, `mdcmd status` (`mdResync`,
  `mdResyncAction`).
- Mover: `/usr/local/sbin/mover` process.
- Disk writes: `/proc/diskstats` sector deltas over a sample window.
- Disks: `/var/local/emhttp/disks.ini` for spindown targets.
- Docker: `docker` CLI; autostart order in
  `/var/lib/docker/unraid-autostart`.
- VMs: `virsh` CLI; autostart symlinks in `/etc/libvirt/qemu/autostart/`.
  Unraid has no guaranteed VM start order, so the observed order is recorded.
- Suspend capability: `/sys/power/state`, `/sys/power/mem_sleep`.

These live in `lib/Unraid.php`, `lib/Interfaces.php`, `lib/Vms.php`,
`lib/Docker.php`, and `lib/Power.php`, so tests can inject fixtures.

### 2.6 Optional Unraid API (read-only)

The API is built into 7.2+ and exposed at `/graphql`, authenticated with an
`x-api-key` header. In v1 it is optional and **read-only**:

- `array.state` and `array.parityCheckStatus` for status display;
- `docker.containers` and `vms.domains` for counts/states in the dashboard.

It is **never** used for mutations in v1. The key is created by the user with
`VIEWER` or fine-grained read permissions, stored in `secrets.cfg` (0600), and
never logged or passed on a command line. Any API error/timeout falls back to
local files; the sleep sequence never depends on the API.

v1.1 will reuse this client with write permission for `array.setState`
(structured result, encrypted-array unlock).

### 2.7 Why PHP + vendored php-mqtt/client

- Stock 7.4.1 has no `python3`; the third-party Python 3 plugin is past its
  advertised EOL (2026-11-30). PHP is already a hard WebGUI dependency.
- PHP 8.4 has `pcntl`, `posix`, `sockets`, `openssl`, `json`, `curl`, and even
  `libvirt`. A daemon, TLS MQTT, HTTP server, signals, and detached processes
  are all possible without extra packages.
- Sharing `Config`/`Validator`/`State` classes between the WebGUI and the
  daemon removes duplicated logic and validation drift.
- `php-mqtt/client` is MIT, PHP 8.0+, and supports QoS 1, LWT with retain,
  TLS/CA, reconnect control, the **retained flag** in subscribe callbacks, and
  loop hooks for publishing state.
- `mosquitto_pub/sub` is rejected: the standard clients take the password on
  the command line (visible in `ps`), and bundling binaries adds a supply-chain
  burden.

---

## 3. Architecture

```
HA button / automation
   │
   ├── MQTT  <prefix>/sleep/set   payload PRESS   QoS 1, not retained
   │        │
   │   mqtt.php (PHP CLI, root, supervised)
   │     ├── vendored php-mqtt/client
   │     ├── drops retained / pre-SUBACK / stale messages
   │     └── publishes availability, state, discovery
   │
   └── HTTP  POST /sleep   Bearer or X-Token
             │
         php -S <bind>:<port> http-router.php (PHP CLI, root, supervised)
             │  auth → allowlist → pre-checks → 202/409/429
             ▼
        shared request handler  (cli.php request)
             │
         single-flight lock (PID file)
             │
         pre-checks (parity / mover / disk writes)
             │
         spawn detached sequence (setsid)
             │
         record running VMs + containers
             │
         stop/pause VMs → stop/pause Docker → optional spindown
             │
         WoL set/verify → publish offline → suspend (mem)
             │
         wake → WoL re-apply → wait network → publish online
             │
         restore Docker → restore VMs → idle
```

### 3.1 Processes

| Process | Language | Responsibility |
|---|---|---|
| `ha-s3-sleep-supervisor` | Bash | top-level daemon: starts/restarts MQTT and HTTP children, owns PID files and the stop flag |
| `mqtt.php` | PHP CLI | MQTT connection, discovery, availability, state publishing, PRESS handoff |
| `php -S ... http-router.php` | PHP CLI | HTTP `/sleep`, `/status`, auth, allowlist |
| `cli.php request` | PHP CLI | shared accept path: lock, pre-checks, spawn sequence |
| `cli.php sequence` | PHP CLI | detached sleep/wake/restore state machine |
| `cli.php ...` | PHP CLI | `status`, `test-wol`, `test-cycle`, `mqtt-test`, `api-test`, `teardown` |
| `rc.ha-s3-sleep` | Bash | `start|stop|restart|status`; detaches the supervisor |
| `ha-s3-sleep.page` + PHP | PHP | WebGUI, CSRF, validation, live lists, log viewer |
| `build.sh` | Bash | stage files, `.txz`, checksum, version bump |

### 3.2 PHP classes

```
lib/
  Config.php        cfg + secrets + list files, atomic writes
  Validator.php     shared field and name validation
  Logger.php        syslog + rotating file, redaction, debug
  State.php         atomic JSON in /var/local, cross-process update lock
  Runner.php        proc_open argv runner + detached spawn, timeouts
  Unraid.php        array/mdstat/mover/diskstats/disks.ini probes
  Interfaces.php    NIC discovery, ethtool parse, WoL apply/verify
  Prechecks.php     parity, mover, disk writes
  Vms.php           list/state/pause/shutdown/hibernate/restore
  Docker.php        list/state/stop/pause/restore/order
  Workloads.php     record/restore decisions, failure isolation
  Power.php         suspend/resume, mem_sleep, immediate-wake detection
  Sequence.php      stage machine, delay, rollback, restore
  Request.php       single-flight lock, prechecks, detached spawn
  Mqtt.php          php-mqtt/client wrapper, discovery, retained rules
  Discovery.php     HA discovery payloads + topic list
  HttpAuth.php      token/auth, CIDR allowlist
  UnraidApi.php     optional read-only GraphQL client
```

Autoload: `vendor/autoload.php` maps the vendored namespaces and
`HaS3Sleep\` → `lib/`. No Composer on the target.

### 3.3 Runtime vs persistent files

RAM:

```
/var/run/ha-s3-sleep/        supervisor.pid, mqtt.pid, http.pid,
                             sleep.lock, stop.flag, offline.request/ack
/var/local/ha-s3-sleep/      state.json, workloads.json, inventory.json,
                             last-wake, request-id
/var/log/ha-s3-sleep.log     runtime log (1 MB, one .1)
```

Flash:

```
/boot/config/plugins/ha-s3-sleep/
  ha-s3-sleep.cfg            scalar settings (0644)
  secrets.cfg                MQTT password, HTTP token, API key (0600)
  vm-include.list            one VM per line
  vm-exclude.list
  docker-include.list
  docker-exclude.list
  docker-order.list          stop order, first stopped first
  discovery-topics.list      for clean uninstall
  ha-s3-sleep.log            optional persistent log (256 KB cap, off)
```

---

## 4. Lifecycle

### 4.1 Start

1. `.plg` post-install hook runs `/etc/rc.d/rc.ha-s3-sleep start` detached.
2. `rc.ha-s3-sleep start`:
   - refuses if already running,
   - clears `stop.flag`,
   - starts `ha-s3-sleep-supervisor` with `setsid`,
   - writes the supervisor PID.
3. Supervisor:
   ```
   while stop.flag absent:
       ensure mqtt.php if MQTT_ENABLED
       ensure php -S ... if HTTP_ENABLED
       handle restart.flag (re-read config)
       sleep 2
   ```
   Each child is started with `setsid`, stdout/stderr redirected to the log,
   and its PID written. A dead child is restarted with 1 s → 60 s backoff,
   reset after 60 s of uptime.
4. Children log their own startup; the MQTT child publishes `online` and
   state; the HTTP child starts listening.

### 4.2 Stop / restart

- `rc.ha-s3-sleep stop`:
  - create `stop.flag`,
  - signal the MQTT child to publish retained `offline` and exit (wait up to
    10 s),
  - terminate the HTTP child and supervisor,
  - remove PID files and flags.
- `restart` = stop + start.
- `status` returns nonzero if the supervisor is missing/dead.
- Cron watchdog every 5 min (`/etc/cron.d/ha-s3-sleep`, recreated at boot):
  `rc.ha-s3-sleep status >/dev/null || rc.ha-s3-sleep start`.
- Boot start is idempotent.
- Settings `Apply` writes config atomically and sets `restart.flag`; the
  supervisor restarts children with the new config.

### 4.3 Crash behavior

- Transport failure (MQTT disconnect, HTTP child exit) is handled by the
  supervisor and the MQTT reconnect loop. No user action needed.
- MQTT process crash: broker publishes the Last Will (`offline`); supervisor
  restarts; on connect it publishes `online` + state.
- Sequence crash mid-way: the lock PID dies. The supervisor checks the lock
  every 30 s; if the PID is dead and `stage != idle`, it runs
  `cli.php recover`, which restores recorded workloads.
- A restarted MQTT child sees `stage != idle` and keeps publishing; it does
  not accept a new PRESS until the lock is free.

### 4.4 Uninstall

`.plg` `Method="remove"`:

1. stop daemon (publishes `offline`),
2. best-effort MQTT teardown: connect with 10 s timeout, publish empty
   retained to every topic in `discovery-topics.list`, empty retained
   availability, disconnect,
3. remove package files, cron entry, runtime files, logs,
4. keep `/boot/config/plugins/ha-s3-sleep/` unless
   `PURGE_ON_UNINSTALL="yes"`.

---

## 5. Configuration

`ha-s3-sleep.cfg`, flat `KEY="value"` lines:

```
SERVICE="enable"
SLEEP_DELAY="10"
DEBUG="no"
LOG_PERSIST="no"
LOG_PERSIST_MAX_KB="256"
PURGE_ON_UNINSTALL="no"

MQTT_ENABLED="yes"
MQTT_HOST=""
MQTT_PORT="1883"
MQTT_USER=""
MQTT_TLS="no"
MQTT_CAFILE=""
MQTT_CLIENT_ID="ha-s3-sleep-<hostname>"
MQTT_PREFIX="unraid/<hostname>"
MQTT_DISCOVERY="yes"
MQTT_DISCOVERY_PREFIX="homeassistant"

HTTP_ENABLED="no"
HTTP_PORT="8765"
HTTP_BIND="127.0.0.1"
HTTP_ALLOWLIST=""

API_ENABLED="no"
API_URL="http://127.0.0.1/graphql"
API_TIMEOUT="5"

PRECHECK_PARITY="yes"
PRECHECK_PARITY_MODE="refuse"     # refuse|wait
PRECHECK_PARITY_FORCE="no"
PRECHECK_MOVER="yes"
PRECHECK_MOVER_MODE="refuse"
PRECHECK_MOVER_FORCE="no"
PRECHECK_DISK="yes"
PRECHECK_DISK_MODE="wait"
PRECHECK_DISK_FORCE="no"
PRECHECK_DISK_KBPS="1024"
PRECHECK_DISK_SAMPLE_S="5"
PRECHECK_WAIT_MAX_S="600"

VM_MODE="none"                    # none|pause|shutdown|hibernate
VM_SELECTION="all"                # all|selected
VM_TIMEOUT="90"
VM_FORCE_OFF="yes"
VM_RESTORE="yes"
VM_RESTORE_DELAY="15"
VM_FAILURE_POLICY="abort"         # abort|continue

DOCKER_MODE="none"                # none|stop|pause
DOCKER_SELECTION="all"
DOCKER_TIMEOUT="30"
DOCKER_RESTORE="yes"
DOCKER_RESTORE_DELAY="15"
DOCKER_START_GAP="2"
DOCKER_FAILURE_POLICY="abort"

WOL_ENABLED="yes"
WOL_INTERFACES=""
WOL_ON_BOOT="no"
WOL_REQUIRE="yes"

SPINDOWN_ENABLED="yes"
SPINDOWN_WAIT_S="30"
SPINDOWN_FORCE="no"
```

`secrets.cfg` (0600, never printed after the first reveal):

```
MQTT_PASSWORD="..."
HTTP_TOKEN="..."
API_KEY="..."
```

Selection lists are plain line files, one name per line, so INI/JSON escaping
can never corrupt a VM or container name.

Validation (`Validator`, shared by UI and CLI):

- ports 1–65535; bind address a valid IPv4/IPv6 literal;
- MQTT host non-empty when MQTT enabled; topic prefix has no `#`, `+`,
  spaces, or leading `/`; client ID has no control characters;
- allowlist entries parse as CIDR;
- API URL is `http(s)`; plain HTTP only to loopback, otherwise HTTPS; timeout
  1–30 s; key required when API enabled;
- interface names exist in the live interface list;
- VM/container names match `^[A-Za-z0-9][A-Za-z0-9_.-]*$` and exist in the
  live list at save **and** at action time;
- modes and policies are in the enumerated sets;
- all subprocess calls use argv arrays (`proc_open`), never a shell;
- secrets written atomically with `0600`; config `0644`.

Safe defaults are as shown: HTTP off, API off, VMs off, Docker off, WoL
required, debug/log/persist off.

---

## 6. Transports

### 6.1 MQTT

Connection:

- MQTT 3.1.1, clean session `true` (no offline command queue).
- Client ID configurable, default `ha-s3-sleep-<hostname>`.
- Keepalive 30 s; `setReconnectAutomatically(false)` and our own jittered
  1 s → 60 s reconnect loop.
- Username/password from `secrets.cfg`, passed to the client in-process.
- TLS: `setUseTls(true)`, peer and peer-name verification on, optional CA
  file. A custom CA is the norm for a local broker; empty means system CAs.
- Last Will: `<prefix>/availability`, payload `offline`, retained, QoS 1.
- On CONNACK: `online` retained, discovery configs, state retained.
- On graceful stop/suspend: `offline` retained before disconnect.
- On wake/reconnect: `online` + current state.
- On discovery disabled: delete existing discovery topics with empty
  retained publishes and clear the stored topic list.

Topics:

| Topic | Direction | Payload |
|---|---|---|
| `<prefix>/sleep/set` | subscribe QoS 1 | exactly `PRESS` |
| `<prefix>/availability` | publish retained QoS 1 | `online` / `offline`, empty to delete |
| `<prefix>/state` | publish retained QoS 1 | state JSON |
| `<disc>/button/<node>/sleep/config` | publish retained | discovery JSON |
| `<disc>/binary_sensor/<node>/wol_ready/config` | publish retained | discovery JSON |
| `<disc>/sensor/<node>/last_sleep_request/config` | publish retained | discovery JSON |
| `<disc>/sensor/<node>/last_refusal_reason/config` | publish retained | discovery JSON |
| `<disc>/sensor/<node>/array_state/config` | publish retained | discovery JSON |
| `<disc>/sensor/<node>/stage/config` | publish retained | discovery JSON |
| `<disc>/sensor/<node>/sleep_duration/config` | publish retained | discovery JSON |

Retained/stale rules (unit-tested):

1. Clean session: the broker does not queue commands while asleep.
2. Any PUBLISH with `retained=1` (callback argument) is dropped and logged.
   A retained `PRESS` can never sleep the host after wake.
3. Messages received before SUBACK are ignored (`ready` flag).
4. Only the exact topic and exact payload `PRESS` are accepted.
5. The request lock rejects duplicates while a sequence/restore runs.
6. After reconnect, a 10 s grace window drops messages already buffered on
   the old socket (defense in depth on top of clean session).

State publishing:

- The MQTT child checks `state.json` (mtime + hash) on every loop iteration
  and publishes retained QoS 1 on change.
- Before suspend, the sequence writes `offline.request`; the MQTT child
  publishes `offline` retained, writes `offline.ack`, and the sequence waits
  up to 10 s before suspending (best effort, logged).
- After resume, the MQTT child reconnects in its loop and publishes `online`
  + state; the sequence waits up to 30 s for `mqtt_connected` before restore
  but never blocks restore forever.

State JSON (retained):

```json
{
  "listener": "online",
  "mqtt_connected": true,
  "http_listening": false,
  "unraid_api": {"enabled": false, "connected": false, "last_error": ""},
  "version": "2026.12.14",
  "last_sleep_request": "2026-12-14T22:10:00Z",
  "last_refusal_reason": "",
  "array_state": "STARTED",
  "stage": "idle",
  "pending": false,
  "wol_ready": true,
  "interfaces": [
    {"name":"eth0","mac":"aa:bb:cc:dd:ee:ff","wol":true,
     "wol_current":"g","driver":"igb"}
  ],
  "last_wake": "2026-12-15T07:00:00Z",
  "sleep_duration_s": 32040,
  "restore_failures": []
}
```

HA discovery:

- One device: identifiers `["ha_s3_sleep_<slug(hostname)>"]`, name
  `Unraid <hostname>`, manufacturer `Unraid`, model `HA S3 sleep`,
  `sw_version`, `configuration_url`, and `connections` with the NIC MACs.
- Button: command topic, `payload_press: "PRESS"`, availability topic.
- Binary sensor `wol_ready`: `value_template: "{{ value_json.wol_ready }}"`.
- Sensors: last request (timestamp), refusal reason, array state, stage,
  sleep duration; templates read the retained state JSON.
- `json_attributes_topic` on the stage sensor exposes interfaces/version/
  restore failures.
- The list of published discovery topics is persisted for uninstall.

Test connection (`cli.php mqtt-test`, CSRF-protected UI action):

- connect with a 10 s timeout, authenticate, publish one state to a private
  `<prefix>/test` topic, disconnect;
- return sanitized JSON `{ok, error}`; never echo credentials.

### 6.2 HTTP

`php -S <bind>:<port> http-router.php`, started only when enabled and the
service is on.

- `POST /sleep`:
  - auth via `Authorization: Bearer <token>` or `X-Token: <token>`,
    constant-time `hash_equals`;
  - allowlist checked before auth; empty allowlist allows all;
  - runs `cli.php request` synchronously for pre-checks, returns:
    - `202 {"status":"accepted"}` — detached sequence queued,
    - `409 {"status":"refused","reason":"..."}` — pre-check refusal,
    - `429 {"status":"busy"}` — lock already held,
    - `401` / `403` — auth / allowlist failure,
    - `405` — wrong method, `404` — unknown path;
  - the response is written and flushed **before** the delay/suspend begins.
- `GET /status`: authenticated JSON mirror of the retained state (listener,
  version, last request, array state, stage, WoL readiness, MQTT state).
- Limits: 4 KB header limit, no body read, 5 s request timeout.
- Headers: `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`.
- Access log: IP, method, path, status; never the token or Authorization
  header. Debug mode adds request metadata only.
- Bind default `127.0.0.1`. UI warning when bound to `0.0.0.0`/`::` with an
  empty allowlist. Plain HTTP is LAN-only or behind a TLS reverse proxy;
  documented.

### 6.3 Shared request handler and lock

Both transports and the UI call `cli.php request`:

1. acquire `/var/run/ha-s3-sleep/sleep.lock`:
   - create with `fopen('x')` (atomic); if it exists, read the JSON PID;
   - if the PID is alive → `busy`;
   - if the PID is dead → remove and retry once.
2. write `last_sleep_request`, request id, `pending=true`, `stage=prechecks`.
3. run pre-checks; refusal → `last_refusal_reason`, publish state, remove the
   lock, return `refused`.
4. spawn the detached sequence:
   `setsid php cli.php sequence --request-id <id> --source <source>` with
   stdout/stderr to the log; the sequence updates the lock with its own PID.
5. return `accepted` immediately.
6. the sequence removes the lock at `idle`.

The lock file is the single source of truth for re-entrancy. A crash leaves a
dead PID; the supervisor and the next request recover it.

### 6.4 Optional API status (read-only)

When `API_ENABLED=yes` and a key is present, the daemon polls a small set of
queries every 15 s and on demand:

- `array { state parityCheckStatus { status running paused progress speed } }`
- `docker { containers { id names state status } }`
- `vms { domains { id name state } }`

Rules:

- POST only to the configured URL with `x-api-key`; never place the key in a
  URL, argv, or log line.
- 5 s timeout, at most one retry, no retry storm; failures set
  `unraid_api.connected=false` and `last_error`, and local data is used.
- The API is never consulted for pre-checks, stop/restore decisions, or
  suspend. v1 performs **no mutations**.
- The key is user-created: Settings → Management Access → API Keys, role
  `VIEWER` or read-only permissions `ARRAY:READ_ANY`, `DOCKER:READ_ANY`,
  `VMS:READ_ANY`.
- `cli.php api-test` (UI button) runs one query with a 10 s timeout and
  returns sanitized `{ok, error}`.
- v1.1 will reuse this client with write permission for `array.setState`.

---

## 7. Sleep sequence

Stages published in `<prefix>/state`:

```
idle → pending → prechecks → stopping_vms → stopping_docker →
spinning_down → suspending → restoring → idle
```

`pending=true` covers accept/delay.

### 7.1 Pre-checks

Each is independently enabled, forceable, and `refuse` or `wait`:

- **Parity/sync/rebuild**: `/proc/mdstat` action words
  (`resync|recovery|check|reshape`) and `mdcmd status` `mdResync != 0`.
  `wait` polls up to `PRECHECK_WAIT_MAX_S`; `refuse` returns immediately.
- **Mover**: `/usr/local/sbin/mover` process present; `wait` polls.
- **Disk writes**: sample `/proc/diskstats` sectors written over
  `PRECHECK_DISK_SAMPLE_S`, convert to KB/s, compare with
  `PRECHECK_DISK_KBPS`; `wait` re-samples up to the max wait.

A refusal publishes a human-readable reason in `last_refusal_reason` and
returns it to HTTP as JSON / to MQTT via the state topic.

### 7.2 Record

Before stopping anything, write `workloads.json` (atomic, 0600):

- containers: name, id, was running, was paused, stop order index,
- VMs: name, uuid, state, mode used, start order index,
- timestamp, request id.

Only running workloads are recorded. Already-paused VMs/containers are
skipped and not restored.

### 7.3 Stop

Order: VMs → Docker → optional spindown.

**VMs** (`VM_MODE`, `VM_SELECTION`, excludes):

- `none`: skip.
- `pause`: `virsh suspend`, restore `virsh resume`. Warn about PCIe/GPU/USB
  passthrough and guest clock drift.
- `shutdown`: `virsh shutdown`, wait `VM_TIMEOUT`, optional
  `virsh destroy` when `VM_FORCE_OFF=yes`, restore `virsh start`.
- `hibernate`: `virsh managedsave`, restore `virsh start` (libvirt restores
  the managed save). Warn about passthrough and duration.
- Skip non-running and already-paused; check libvirt before acting and skip
  gracefully when VMs are disabled.
- The observed `virsh list --name` order is the restore order.

**Docker** (`DOCKER_MODE`, `DOCKER_SELECTION`, excludes):

- `stop`: `docker stop -t <timeout>`, restore `docker start`.
- `pause`: `docker pause`, restore `docker unpause`; warn about network and
  timer effects.
- Stop order: `docker-order.list` first, otherwise reverse of
  `/var/lib/docker/unraid-autostart`; restore in reverse of the stop order.
- Handle restarting/unhealthy/compose containers in place (never recreate).
- Check the Docker socket/service; skip gracefully when Docker is disabled.
- Warn (UI + docs) to exclude a Mosquitto container running on the same host.

**Spindown** (optional):

- `sync`, poll `hdparm -C` until standby or `SPINDOWN_WAIT_S`; only
  `hdparm -y` when `SPINDOWN_FORCE=yes`. Never force by default.

Failure handling:

- `abort` (default): a stop failure triggers rollback of everything already
  stopped, then abort without suspending.
- `continue`: log the failure, keep going, surface it in state and logs.
- Per-item isolation: one bad VM/container never blocks the rest in
  `continue` mode.

### 7.4 WoL + suspend

1. Resolve selected interfaces, `ethtool -s <if> wol g`, verify
   `Wake-on: g` (retry once). Log per interface. If none is ready:
   `wol_ready=false`; abort by default (`WOL_REQUIRE=yes`) or continue with
   an explicit override.
2. `sync`.
3. Write `offline.request`; wait up to 10 s for `offline.ack` (MQTT child
   publishes retained `offline`). If MQTT is disabled or fails, proceed and
   log.
4. Verify `mem` is in `/sys/power/state`; if `/sys/power/mem_sleep` offers
   `[deep]`, prefer it; write `mem`.
5. Unsupported suspend → abort, roll back, publish the reason.

### 7.5 Wake and restore

1. `stage=restoring`; re-apply WoL; optionally `WOL_ON_BOOT`.
2. Wait for the network: ping the default gateway (or a configured host)
   until timeout; log the elapsed time.
3. MQTT child reconnects and publishes `online` + state (the sequence waits
   up to 30 s for `mqtt_connected`, then continues).
4. Wait for the Docker socket / libvirt if they were used
   (`VM_RESTORE_DELAY` / `DOCKER_RESTORE_DELAY`).
5. Restore Docker in original start order, `DOCKER_START_GAP` between starts.
6. Restore VMs in reverse stop order.
7. Only items recorded as stopped by this plugin are restored; anything the
   user started during sleep is left alone.
8. Per-item failures are logged, reported in `restore_failures`, and never
   block the remaining restores.
9. `stage=idle`, `pending=false`, publish final state; log wake time and
   sleep duration (`last_wake`, `sleep_duration_s`).

### 7.6 Failure and edge cases

- **Suspend write fails**: restore everything, publish
  `last_refusal_reason="suspend failed"`.
- **Immediate wake** (resumed in < 5 s without a request): treat as a failed
  suspend, restore, publish `"woke immediately"`.
- **Sequence crash mid-way**: dead lock PID; supervisor recovery restores
  recorded workloads if they are still stopped.
- **No state file after boot**: daemon starts `idle`; it does not invent
  state. Unraid's own autostart applies.
- **Power loss while asleep**: RAM state is gone; plugin starts idle and
  documents that autostart, not this plugin, decides what runs.
- **Immediate re-request while restoring**: lock rejects it (`busy`).
- **MQTT broker down at boot**: daemon runs, retries; HTTP/UI still work.

### 7.7 `DRY_RUN=1`

- Replaces suspend, `docker`, `virsh`, `hdparm`, and `ethtool -s` with
  logged no-ops (configurable to simulate failures).
- Runs the full state machine, record/restore, and logging without sleeping
  or stopping anything.
- Used by unit/integration tests and the UI "Test stop/restore" dry run.

---

## 8. WoL and interface detection

Detection (`/sys/class/net/*`):

1. Skip `lo`, `docker*`, `br-*`, `veth*`, `virbr*`, `vhost*`, `tun*`,
   `tap*`, `wg*`, and VLAN interfaces (`*.vlan`, names containing `.`).
2. Skip bridge/bond masters (`bridge/` or `bonding/` present).
3. Include physical members of bridges/bonds:
   `/sys/class/net/<bridge>/brif/*`,
   `/sys/class/net/<bond>/bonding/slaves`.
4. Require Ethernet (`type=1`, `device/` exists); skip wireless
   (`phy80211`).
5. MAC from `/sys/class/net/<if>/address`; prefer `ethtool -P` permanent
   MAC when available.
6. WoL support/current from `ethtool <if>`:
   `Supports Wake-on:` and `Wake-on:`.
7. Driver from `ethtool -i <if>`.

Apply/verify:

- `ethtool -s <if> wol g`, then `ethtool <if>` must show `Wake-on: g`.
- Retry once; log success/failure per interface.
- Touch only the WoL setting (never speed, duplex, offloads).
- No ready interface → warning, `wol_ready=false`, abort by default.
- Re-apply after resume and optionally at daemon boot.
- Settings table shows name, MAC, driver, supported modes, current mode;
  checkboxes select interfaces (default: all supporting WoL).
- MACs go into state JSON and the HA device `connections`, so the
  `wake_on_lan` integration can target them.

---

## 9. Settings WebGUI

`ha-s3-sleep.page`: `Menu="Settings"`, under Settings → Utilities, plugin
icon.

Because PHP-FPM runs as root, the page can use `HaS3Sleep\*` directly for
read-only data and call `cli.php` (via `proc_open` argv) for detached
actions.

Sections:

1. **Status** — supervisor/MQTT/HTTP PIDs, service state, stage, last
   request/refusal, WoL ready, array state, API connected, version, HA topics
   and commands. Auto-refresh every 5 s via `status.php`.
2. **General** — enable service, sleep delay, debug, persistent log + cap,
   purge-on-uninstall.
3. **MQTT** — host, port, user, password (blank = unchanged), TLS, CA file,
   client ID, prefix, discovery toggle + prefix, **Test connection**.
4. **HTTP** — enable, port, bind, allowlist, token status, **Regenerate**
   (new token shown once), bind warning.
5. **Unraid API (optional, read-only)** — enable, endpoint (default
   `http://127.0.0.1/graphql`), user-created API key (blank = keep; `VIEWER`
   or read-only permissions), **Test API**, connection status.
6. **Pre-checks** — parity/mover/disk enable, mode, force, thresholds,
   sample/wait.
7. **VMs** — mode, all/selected, live checkboxes, exclude list, timeout,
   force-off, restore toggle/delay, failure policy, libvirt status.
8. **Docker** — mode, all/selected, live checkboxes, exclude list, timeout,
   restore toggle/delay, start gap, stop order, failure policy, Docker
   status, broker-container warning.
9. **Interfaces** — live table, selection, **Test WoL setup**.
10. **Logging** — level, persistent cap/warning, live viewer, download.
11. **Array (informational)** — v1 keeps the array running; array stop/start
    is planned for v1.1 via the Unraid API.

Actions (POST + CSRF + `hash_equals`):

- Apply/save.
- Test MQTT connection.
- Test Unraid API connection.
- Test WoL setup (real set+verify, no sleep).
- Test stop/restore (dry run default; optional real cycle without sleeping).
- Send test sleep (confirmation; the host will suspend).
- Restart daemon.
- Regenerate HTTP token (reveal once).
- View/download log.

Security:

- Every POST validates CSRF; all output HTML-escaped.
- Credentials are never rendered: MQTT password/API key blank = keep; HTTP
  token shown only once at generation.
- Names are re-validated against live lists in `Validator` before any
  action; commands use `proc_open` argv arrays, never a shell.
- Log viewer escapes HTML; download only whitelisted basenames under the
  plugin log dirs (no traversal).
- The page is root-capable by design, so keeping CSRF, validation, and
  output escaping correct is a release blocker.

Live data (VMs/containers/interfaces/status) comes from the classes directly;
long actions call:

```
php cli.php request --source ui --json
php cli.php test-cycle --mode dry|real
php cli.php test-wol --json
php cli.php mqtt-test --json
php cli.php api-test --json
```

with `proc_open` argv arrays and a timeout.

---

## 10. Logging

- Syslog tag `ha-s3-sleep` via PHP `openlog`/`syslog`; Bash uses
  `logger -t ha-s3-sleep`.
- `/var/log/ha-s3-sleep.log`, size rotation at 1 MB, one `.1`.
- Optional `/boot/config/plugins/ha-s3-sleep/ha-s3-sleep.log`, strict cap
  (default 256 KB, one `.1`), off by default, with a flash-wear warning.
- Normal level: listener start/stop, MQTT connect/disconnect, API
  connect/error, request accepted/refused, stage transitions, per-item
  workload results, WoL results, wake time, sleep duration, errors.
- Debug level: MQTT topic/payload (redacted, truncated, control characters
  stripped), HTTP request metadata (no headers/tokens), every subprocess
  argv/exit code/output, pre-check samples, state snapshots.
- Redaction: MQTT password, HTTP token, API key, `Authorization`/`X-Token`,
  secrets file contents. No `set -x` near secrets.
- Rotation uses `flock` in PHP; short atomic appends in Bash.

---

## 11. Packaging and repository

```
ha-s3-sleep/
  ha-s3-sleep.plg
  build.sh
  README.md
  CHANGELOG.md
  LICENSE
  package/usr/local/emhttp/plugins/ha-s3-sleep/
    ha-s3-sleep.page
    save.php
    action.php
    status.php
    log.php
    download.php
    include/bootstrap.php
    lib/*.php
    bin/
      ha-s3-sleep            Bash wrapper -> cli.php
      ha-s3-sleep-supervisor Bash supervisor
      rc.ha-s3-sleep         Bash rc
      cli.php
      mqtt.php
      http-router.php
    vendor/
      autoload.php
      php-mqtt/client/...
      psr/log/...
      myclabs/php-enum/...
      LICENSES/
    images/ha-s3-sleep.png
    icons/ha-s3-sleep.png
    default.cfg
    README.md
  tests/
    run.php                  tiny assertion harness
    fixtures/
    test_*.php
    shell/                   shellcheck targets
  examples/home-assistant/
    button.yaml
    automation.yaml
    rest_command.yaml
    wake_on_lan.yaml
    ping.yaml
    dashboard.yaml
    README.md
  .github/workflows/ci.yml
```

`.plg`:

- `min="7.4.0"`; pre-install guard also parses `/etc/unraid-version` and
  refuses older.
- Downloads the `.txz` from
  `https://github.com/turbatus/ha-s3-sleep/releases/download/2026.12.14/ha-s3-sleep-2026.12.14.txz`
  with `<SHA256>`.
- Install script, before any state change:
  - verifies `php` exists and is ≥ 8.0;
  - verifies `pcntl`, `posix`, `sockets`, `openssl`, `json` are loaded;
  - stops a running daemon and removes stale package files;
  - `upgradepkg --install-new --reinstall`;
  - installs the cron watchdog and `/etc/rc.d/rc.ha-s3-sleep` symlink;
  - starts the daemon detached;
  - prints HA setup hints.
- Remove script:
  - MQTT teardown with timeout,
  - stop daemon + supervisor, remove cron/symlink,
  - delete package files, runtime files, logs,
  - keep config unless `PURGE_ON_UNINSTALL="yes"`.

`build.sh`:

- `set -euo pipefail`; metadata constants at the top:
  ```
  REPO="turbatus/ha-s3-sleep"
  AUTHOR="turbatus"
  SUPPORT_URL="https://forums.unraid.net/topic/YOUR-SUPPORT-THREAD/"
  PLUGIN_NAME="HA S3 sleep"
  PLUGIN_SLUG="ha-s3-sleep"
  VERSION="${1:-2026.12.14}"
  ```
- Stage files with root ownership and sane permissions; create
  `tar --owner=0 --group=0 -cJf`.
- Compute SHA256; update `.plg` version/checksum/URL in one place.
- `--clean`; works on Linux/WSL and GitHub Actions; local Windows can build
  with bsdtar.

CI (Ubuntu):

- `shellcheck -x` for `build.sh`, `bin/*`, `.plg` extracted scripts;
- `php -l` for every PHP file;
- `php tests/run.php`;
- `build.sh`; artifact upload;
- tag job creates the GitHub release with `.plg` + `.txz`.

README: install from the `.plg` URL, PHP requirement, HA discovery,
MQTT/HTTP setup, WoL/BIOS notes, safety warnings, Community Applications
submission notes (raw `.plg` URL, icon, support thread).

---

## 12. Testing

PHP test harness (`tests/run.php`), fixtures, and an injected `Runner`.

| Area | Coverage |
|---|---|
| Interface detection | physical vs docker/veth/bridge/bond/VLAN/wifi; bond/bridge members; MAC; WoL support parsing; `ethtool -s` success/failure; no-WoL abort/override |
| Pre-checks | parity/resync/check, mover, disk-write rate, force, refuse/wait/timeout |
| VMs | pause/shutdown/hibernate; timeout + destroy; skip non-running/paused; libvirt down; restore only recorded; failed stop rollback; failed restore continues; order |
| Docker | stop/pause; all/selected/excluded; stop order; already paused; restarting/unhealthy; failed stop rollback; failed start continues; compose container untouched |
| State/lock | record before stop; restore only stopped; no state file on boot; atomic writes; 0600; stale PID recovery; duplicate request busy |
| MQTT | exact `PRESS`; retained dropped; pre-SUBACK dropped; QoS 1; reconnect grace; discovery payloads; empty-retained teardown; secret redaction |
| HTTP | 401/403/200/202/409/429/404/405; header limit; no token in logs; allowlist before auth |
| API | optional read-only queries; timeout/401/500 fallback to local; no key in URL or logs; no mutations emitted |
| Config | invalid ports/CIDR/modes/names; shell metacharacters rejected; secrets 0600; token reveal once |
| Full flow | `DRY_RUN=1`: request → prechecks → record → stop → restore → idle; stages; rollback on simulated failures |

Harness:

- `HA_S3_SLEEP_TEST_ROOT`, `HA_S3_SLEEP_SYSFS`, `HA_S3_SLEEP_PROC`,
  `HA_S3_SLEEP_VAR`, `HA_S3_SLEEP_BOOT` redirect all paths.
- `tests/fixtures/` contains fake `/sys/class/net` trees, `ethtool` output,
  `virsh`/`docker` output, `/proc/mdstat`, `diskstats`.
- `Runner` is injectable; mocks record argv and return fixture output/exit
  codes.
- `DRY_RUN=1` for flow tests.
- `tests/run.php` runs unit tests; `tests/shell/` is a shellcheck target.
- CI is authoritative; this Windows machine has no PHP/shellcheck/WSL.

Manual checklist for the real 7.4 server:

1. Confirm PHP-FPM pool user (`grep` above) and PHP modules.
2. Install; Plugins page, Settings page, daemon status, boot start.
3. Settings validation; CSRF; live VM/container/interface lists.
4. MQTT test; discovery entities; manual button press.
5. Retained `PRESS` does not sleep; clearing it and publishing a live
   `PRESS` does.
6. HTTP status/auth/allowlist; 202/409/429; bind warning.
7. WoL test; `ethtool` before/after; wake from S3 (and S5 if BIOS allows).
8. VM pause/shutdown/hibernate on a test VM without passthrough; restore.
9. Docker stop/pause; exclude Mosquitto; restore order.
10. Failure injection: short VM timeout, abort/rollback; restore failure.
11. Full sleep/wake with VMs + containers; stage sensor; duration.
12. Immediate wake / rollback.
13. Power loss and reboot with no state file.
14. Logs: debug on/off, rotation, persistent log, download, no secrets.
15. Uninstall: discovery/availability removed, daemon stopped, config kept;
    purge removes config.
16. HA dashboard button, automation, rest_command, wake_on_lan, ping.
17. Reboot with broker down, then broker up → `online`.
18. API (optional): user-created key, **Test API**, connected status; a
    wrong/revoked key falls back to local data with a clear error.

Cannot be verified without real hardware: actual S3 entry/wake, BIOS WoL/ErP,
WoL from S5, NIC driver quirks, bond/bridge WoL, VM passthrough
pause/hibernate, Docker restart policies, user TLS broker/CA, HA discovery
UI, flash wear, exact `virsh`/`docker` versions.

---

## 13. Implementation phases (small commits)

1. **Scaffold** — git init, README skeleton, MIT license, `.gitignore`,
   `PLAN.md`, metadata constants, CI skeleton.
2. **Core** — `Config`, `Validator`, `Logger`, `State`, `Runner`, paths,
   lock; tests.
3. **Interfaces/WoL** — detection, parsing, apply/verify; tests.
4. **Pre-checks** — parity, mover, diskstats; force/wait; tests.
5. **Workloads** — VM/Docker record, stop, restore, rollback, ordering;
   tests.
6. **Sequence** — stage machine, suspend/resume, delay, rollback, DRY_RUN;
   tests.
7. **MQTT** — vendor packages, wrapper, retained rules, discovery,
   availability, teardown, test connection; tests.
8. **HTTP** — router, auth, allowlist, status; tests.
9. **Daemon/lifecycle** — supervisor, rc, boot, watchdog, crash recovery.
10. **WebGUI** — page, save/action/status/log/download, CSRF, validation,
    live lists, token reveal.
11. **Packaging** — `.plg`, `build.sh`, icon, checksum, uninstall, CI
    release.
12. **Docs** — README, HA YAML, troubleshooting; self-review; manual
    checklist.

Commits use `feat:`, `fix:`, `test:`, `docs:`, `build:` and one logical unit
each.

---

## 14. Risks and mitigations

| Risk | Mitigation |
|---|---|
| WebGUI PHP runs as root | CSRF + `hash_equals` on every POST; strict allowlists; argv-only subprocesses; escaped output; code review gate |
| Vendored MQTT deps drift | Pin versions; include MIT notices; CI tests; documented update procedure |
| S3 unavailable / s2idle only | Verified `mem` and `[deep]`; still fail clearly if the host changes |
| No WoL-capable NIC | Abort by default; UI test; clear log; explicit override |
| VM/Docker restore leaves a half-stopped system | Record only running; abort+rollback default; per-item reporting; crash recovery |
| MQTT retained/stale `PRESS` | Clean session, retained-flag drop, exact payload, lock, grace window; tests |
| Secrets leaked | 0600 secrets, in-process password, redaction, reveal-once token |
| Shell injection | argv arrays, no shell, strict name regex, live-name validation |
| Flash wear | Persistent log off by default; strict cap |
| Uninstall leaves retained discovery | Persisted topic list; empty-retained teardown; timeout |
| `php -S` is single-threaded | Only two routes, bounded prechecks, no body reads; documented as LAN/reverse-proxy only |
| PHP-FPM root assumption changes | Readiness check; if non-root, add a root control socket before shipping |
| No array stop in v1 | Explicitly documented; v1.1 via API `array.setState` |

---

## 15. Open items

### 15.1 Confirmed on the target host

The readiness output above is the baseline: PHP 8.4.28 with the required
extensions, `/sys/power/state` = `freeze mem`, `/sys/power/mem_sleep` =
`s2idle [deep]`, and `/graphql` alive. `python3` is absent and no longer
relevant.

One confirmation remains:

```bash
grep -E '^\s*(user|group)\s*=' /etc/php-fpm.d/www.conf
```

Expected: `user = root`, `group = root`. If not, the WebGUI must proxy
privileged actions to the root daemon; the plan will add a control socket
before implementation.

### 15.2 Metadata

- Repo: `turbatus/ha-s3-sleep` ✅
- Author: `turbatus` ✅
- Plugin name: `HA S3 sleep` ✅
- Support URL: **placeholder** —
  `https://forums.unraid.net/topic/YOUR-SUPPORT-THREAD/`; replace before
  publishing to Community Applications.

### 15.3 Deferred backlog

- v1.1: array stop/start via `array.setState` in the Unraid API (structured
  result, optional encrypted-array unlock), with a user key that has write
  permission and autostart reconciliation.
- v1.1: per-VM mode overrides (`name=mode`).
- Later: S5/shutdown mode, scheduled sleep, second broker, metrics.

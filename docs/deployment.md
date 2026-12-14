# Deployment procedure

This is the production runbook for **HA S3 sleep** on Unraid 7.4+.

## 1. What you will have afterwards

- One daemon that supervises two optional transports: MQTT (primary) and HTTP (optional).
- A Sleep command on `<prefix>/sleep/set` with payload `PRESS`.
- Retained availability with Last Will `offline`, retained JSON state, and Home Assistant discovery.
- Wake-on-LAN armed before suspend and re-applied after resume.
- A sleep sequence with pre-checks, optional VM/Docker stop-restore, rollback and crash recovery.
- Optional read-only Unraid API status with a user-supplied key.

The plugin runs on stock PHP 8.4 CLI. There is no Python, Composer, npm or network dependency at runtime.

## 2. Prerequisites

### Host

- Unraid **7.4.0 or newer** only. The `.plg` declares `min="7.4.0"` and a pre-install script also checks `/etc/unraid-version`.
- Kernel sleep state `mem` available:

  ```bash
  cat /sys/power/state
  ```

- Real deep S3 selected:

  ```bash
  cat /sys/power/mem_sleep
  ```

  Must show `s2idle [deep]`. If it shows `[s2idle] deep`, run `echo deep > /sys/power/mem_sleep` and persist with `mem_sleep_default=deep` on the syslinux `append` line.

- A physical NIC that supports magic-packet wake:

  ```bash
  ethtool eth0 | grep -i wake-on
  ```

  Look for `Supports Wake-on: ...g...`.

- An MQTT broker reachable while the host is asleep. Do **not** run it in a VM/container that this plugin stops.

### Known platform quirk — Gigabyte B550

On Gigabyte B550 boards, including the **B550I AORUS PRO AX**, the AMD GPP PCIe bridges (`1022:1483`) wake immediately after S3 entry and the firmware wedges. Symptoms: `PM: suspend entry (deep)` is the last log line, fans spin, keyboard/power button/reset all dead.

The plugin already fixes this at daemon startup and array start by disabling wake on `0000:00:01.1` and `0000:00:03.1`. It deliberately leaves USB wake, power-button wake and NIC WoL alone. Verify after start:

```bash
grep -E 'GPP0|GPP8' /proc/acpi/wakeup
```

Both should show `disabled`, while `XHC0`, `PTXH`, `GP12`, `GP13` remain enabled.

If you cannot install the updated plugin yet, the manual equivalent is:

```bash
echo disabled | tee /sys/bus/pci/devices/0000:00:01.1/power/wakeup
echo disabled | tee /sys/bus/pci/devices/0000:00:03.1/power/wakeup
```

### BIOS settings

- Sleep mode: **S3**, not Auto.
- **Wake on LAN: enabled** (required for magic-packet wake).
- **ErP Ready: disabled** — ErP removes standby power from the NIC.
- Disable USB Wake/RTC Wake only if you do not need them; do not disable the USB wake lines in `/proc/acpi/wakeup` on Gigabyte B550.
- If S3 still fails, try disabling Above 4G Decoding / Resizable BAR and update BIOS/AGESA.

## 3. Build the release (if building from source)

On any Linux machine with `bash`, `tar`, `sha256sum` and `sed`:

```bash
php tools/make-default-cfg.php
php tools/make-icon.php
tools/build.sh
```

Outputs:

```text
dist/ha-s3-sleep-package-2026.12.14-x86_64-1.txz
dist/ha-s3-sleep.plg
ha-s3-sleep.plg          # repository-root copy used by raw GitHub installs
```

Verify integrity:

```bash
sha256sum dist/*.txz
grep '<SHA256>' dist/ha-s3-sleep.plg
xmllint --noout ha-s3-sleep.plg
```

The hash in the `.plg` must match the `.txz` exactly.

## 4. Publish on GitHub

1. Create a GitHub release tagged `2026.12.14` (matching `src/lib/Version.php`).
2. Upload **the exact** `dist/ha-s3-sleep-package-2026.12.14-x86_64-1.txz` from step 3.
3. Commit and push the generated root `ha-s3-sleep.plg`.
4. Confirm this URL serves the committed `.plg`:

   ```text
   https://raw.githubusercontent.com/turbatus/ha-s3-sleep/main/ha-s3-sleep.plg
   ```

5. Before submitting to Community Applications, replace the placeholder support URL in `ha-s3-sleep.plg.template` and rebuild. See `docs/community-apps.md`.

## 5. Install on Unraid

1. Unraid WebGUI → **Plugins → Install Plugin**.
2. Paste:

   ```text
   https://raw.githubusercontent.com/turbatus/ha-s3-sleep/main/ha-s3-sleep.plg
   ```

3. Confirm install. The plugin downloads the `.txz`, verifies SHA256, installs it, creates config on flash, links `/etc/rc.d/rc.ha-s3-sleep`, installs a 5-minute cron watchdog and starts the daemon.
4. Open **Settings → HA S3 sleep** (crescent-moon icon).

If the installer reports a version error, you are on an unsupported Unraid release.

## 6. First-time configuration

Configure in the order below, clicking **Apply** at the end. Every POST carries the WebGUI CSRF token and is validated server-side.

### General

- **Enable the sleep listener**: yes.
- **Delay before sleeping**: default 10 s. Increase if you want more time to react.

### MQTT

- **Enable MQTT**: yes.
- **Broker host**: IP or hostname of your broker.
- **Broker port**: `1883`, or `8883` for TLS.
- **Username/password**: optional. Blank password keeps the existing one; use the clear checkbox to remove it.
- **TLS**: enable if the broker uses TLS; supply a CA file for a private CA.
- **Client ID**: leave blank to use `ha-s3-sleep-<hostname>`.
- **Topic prefix**: leave blank for `unraid/<hostname>`.
- **Home Assistant discovery**: yes.
- **Discovery prefix**: `homeassistant` unless HA uses something else.

Click **Test MQTT** before applying. The settings page shows the exact topics.

### HTTP (optional)

- **Enable HTTP API**: leave off unless needed.
- Bind `127.0.0.1` by default. If you must bind `0.0.0.0`, fill **IP allowlist** and use a TLS reverse proxy.
- A token is generated on first save. It is masked on the page; use **Reveal token** or **Rotate HTTP token**.
- Endpoints: `POST /sleep`, `GET /status`.

### Unraid API (optional, read-only)

- Leave off unless you want status enrichment.
- If enabled, supply an API key. No API mutations are performed in v1.

### Pre-checks

- Parity/sync, mover and disk-write checks default to refuse or wait.
- Per-check force switches allow `force=1` from HTTP/UI only. MQTT presses never force.

### VMs and Docker

Both disabled by default. Enable one at a time after the base sleep path is proven.

- Choose mode: `none`, `pause`, `shutdown`, `hibernate` for VMs; `none`, `stop`, `pause` for containers.
- Choose all-except-excluded or only-selected and tick the live lists.
- Set timeouts and restore delays (default 15 s after network returns).
- Failure policy `abort` rolls back and refuses sleep; `continue` logs and proceeds.

### Wake-on-LAN

- Keep **Prepare WoL** and **Refuse without working WoL** enabled.
- Confirm the NIC table shows your MAC and `Supports Wake-on` includes `g`.
- Leave **Selected interfaces** empty to use all capable NICs, or tick specific ones.
- **Re-apply WoL when daemon starts** is optional; the plugin always re-applies after resume.

### Logging

- Debug off by default. Enable temporarily when troubleshooting.
- Persistent log off by default; if enabled it is strictly capped and writes to flash.

Click **Apply**. The daemon restarts automatically.

## 7. Verify the installation

In the status panel you should see:

- Daemon: running
- MQTT client: running when MQTT is enabled
- Listener: online
- Stage: idle
- Topics resolved with your hostname

CLI equivalents:

```bash
php /usr/local/emhttp/plugins/ha-s3-sleep/cli.php status
php /usr/local/emhttp/plugins/ha-s3-sleep/cli.php config
php /usr/local/emhttp/plugins/ha-s3-sleep/cli.php interfaces
php /usr/local/emhttp/plugins/ha-s3-sleep/cli.php topics
```

Service control:

```bash
/etc/rc.d/rc.ha-s3-sleep status
/etc/rc.d/rc.ha-s3-sleep restart
/etc/rc.d/rc.ha-s3-sleep stop
/etc/rc.d/rc.ha-s3-sleep start
```

Logs:

```text
/var/log/ha-s3-sleep.log
/var/local/ha-s3-sleep/state.json
/var/local/ha-s3-sleep/workloads.json
```

## 8. Test sequence — do this before enabling workload handling

1. **Probe WoL** — settings page → **Test WoL (probe)**. No changes are made.
2. **Apply WoL** — tick “Apply changes for real”, then **Test WoL**. Verify `Wake-on: g`.
3. **Dry-run cycle** — with “Apply changes for real” unchecked, click **Test stop/restore**. Nothing is stopped.
4. **Real test sleep** — with “Apply changes for real” checked, click **Send test sleep** and confirm. The host sleeps after the configured delay.
5. **Wake by magic packet** from another machine on the same L2 network:

   ```bash
   wakeonlan -i <broadcast-address> <MAC>
   ```

   Home Assistant’s `wake_on_lan` switch works too.

6. After wake, confirm:

   ```bash
   ethtool eth0 | grep -i wake-on
   cat /var/local/ha-s3-sleep/state.json
   tail -50 /var/log/ha-s3-sleep.log
   ```

   `Wake-on: g` should be restored, `stage` should be `idle`, and the log should show suspend, wake and duration.

7. Only after a clean cycle, enable VM/Docker handling and repeat the test cycle and real sleep.

Fallback during testing: if the host must be woken manually, keyboard/power button should work — that still confirms S3 entry and resume.

## 9. Home Assistant

After MQTT is connected, HA should discover one device named **HA S3 sleep** with:

- a Sleep button,
- listener and WoL binary sensors,
- stage, last wake, sleep duration, array state and last-refusal sensors.

Manual YAML, automations, `rest_command`, WoL switch, ping sensor and stage-sensor usage are in `docs/home-assistant.md`.

Important: keep the broker outside the group of VMs/containers the plugin stops.

## 10. Upgrades

1. Replace the plugin URL in Unraid and reinstall, or let Plugin Manager detect the new version.
2. The `.plg` removes old `.txz` files, installs the new package and restarts the daemon.
3. Config and secrets on flash are preserved.
4. Re-run `cli.php config` and one dry-run test cycle after the upgrade.

## 11. Uninstall

Plugin Manager removal:

1. Stops the daemon.
2. Connects to MQTT, removes all discovery entities and publishes retained `offline` availability.
3. Removes the package, rc link and cron entry.
4. Keeps `/boot/config/plugins/ha-s3-sleep/` unless `PURGE_ON_UNINSTALL='yes'` is set first.

To purge config as well, set it before uninstalling:

```bash
# /boot/config/plugins/ha-s3-sleep/ha-s3-sleep.cfg
PURGE_ON_UNINSTALL='yes'
```

## 12. Troubleshooting and rollback

| Symptom | Check |
| --- | --- |
| Button unavailable in HA | MQTT connection, broker availability, discovery prefix |
| Sleep refused | `last_refusal_reason` in state panel / `state` topic |
| WoL does not wake | BIOS WoL enabled, ErP disabled, `Wake-on: g`, same-L2 magic packet, NIC `power/wakeup=enabled` |
| S3 wedges on Gigabyte B550 | `grep -E 'GPP0\|GPP8' /proc/acpi/wakeup`; restart daemon to reapply quirk |
| HTTP 401/403 | Bearer token or `X-Token`, IP allowlist |
| VM/Docker not restored | `workloads.json`, failure policy, restore delay |
| No log | Debug off is normal for key events only; enable debug temporarily |

Emergency rollback:

```bash
/etc/rc.d/rc.ha-s3-sleep stop
php /usr/local/emhttp/plugins/ha-s3-sleep/cli.php mqtt-remove
php /usr/local/emhttp/plugins/ha-s3-sleep/cli.php recover
```

Then uninstall from Plugin Manager. If a sleep wedges the machine, hard power-cycle it and run `recover` after boot; the RAM workload record is lost only on power loss, not on S3.

## 13. File reference

| Path | Purpose |
| --- | --- |
| `/boot/config/plugins/ha-s3-sleep/ha-s3-sleep.cfg` | Settings |
| `/boot/config/plugins/ha-s3-sleep/secrets.cfg` | Secrets, mode `0600` |
| `/var/local/ha-s3-sleep/` | State and workload record, survives S3 |
| `/var/run/ha-s3-sleep/` | PIDs, locks, stop flag |
| `/var/log/ha-s3-sleep.log` | RAM log |
| `/usr/local/emhttp/plugins/ha-s3-sleep/` | Installed plugin |

Support URL is still a placeholder and must be replaced before Community Applications submission.

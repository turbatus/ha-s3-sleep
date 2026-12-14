# Changelog

## 2026.12.14

- Initial release.
- Unraid 7.4+ only; refuses older versions.
- MQTT sleep command with retained availability, retained JSON state and Home Assistant discovery.
- Optional authenticated HTTP transport with IP allowlist.
- Wake-on-LAN detection, arming, verification, boot/resume re-apply and MAC publishing.
- Configurable parity, mover and disk-write pre-checks with per-check force overrides.
- Optional VM pause/shutdown/hibernate and Docker stop/pause with restore, exclusion lists and failure policies.
- Single-flight sleep sequence with rollback, crash recovery and dry-run mode.
- PHP 8.4 runtime with vendored `php-mqtt/client`; no Python or Composer needed.
- Gigabyte B550 S3 workaround: disables wake on the AMD GPP PCIe bridges at daemon startup and array start.
- Realtek WoL workaround: toggles `wol d` then `wol g` when arming, because some RTL8125/`r8169` chips keep reporting `g` with stale PME state.

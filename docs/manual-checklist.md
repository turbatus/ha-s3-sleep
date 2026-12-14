# Manual hardware checklist

Automated tests cover configuration parsing, MQTT message handling, discovery payloads, HTTP auth, stop/restore logic and the sleep sequence with fakes. The following must be checked on real hardware before release.

## S3 support

- [ ] `cat /sys/power/state` contains `mem`.
- [ ] `cat /sys/power/mem_sleep` shows the expected mode (`deep` preferred for real S3).
- [ ] With no VMs/containers running and WoL prepared, `echo -n mem > /sys/power/state` suspends and the machine returns with `tail /var/log/ha-s3-sleep.log`.
- [ ] Wake time is reported in the state topic and the settings panel.

## Wake-on-LAN

- [ ] `ethtool <iface>` reports `Supports Wake-on: g`.
- [ ] The settings table shows the expected MAC address for every physical NIC.
- [ ] `Test WoL (probe)` succeeds; `Test WoL` with "Apply changes for real" sets `Wake-on: g`.
- [ ] After a real sleep, the magic packet sent from a second machine wakes the server without touching the power button.
- [ ] Realtek RTL8125/`r8169`: WoL still works after the driver is re-armed with `wol d` then `wol g`; `ethtool eth0` reports `Wake-on: g` after wake.
- [ ] Gigabyte B550: the plugin's GPP quirk disables wake on `0000:00:01.1` and `0000:00:03.1`; `grep -E 'GPP0|GPP8' /proc/acpi/wakeup` shows `*disabled`, USB wake lines stay enabled.
- [ ] Bond and bridge members are handled; bridge masters are not armed.

## Workloads

- [ ] With VM mode `pause`, running VMs resume after wake; already-paused and off domains stay untouched.
- [ ] With VM mode `shutdown`, guests shut down cleanly and restart after network is back.
- [ ] With VM mode `hibernate`, `virsh managedsave`/restore round-trips.
- [ ] Container stop order is reverse autostart and start order matches the configured order.
- [ ] An excluded VM/container is never stopped or restored.
- [ ] A forced `virsh destroy` is only used when `VM_FORCE_OFF` is enabled.
- [ ] With `*_FAILURE_POLICY=continue`, a failed item is logged but other items and sleep proceed.
- [ ] With `*_FAILURE_POLICY=abort`, a failed stop rolls everything back and refuses sleep.

## Recovery and safety

- [ ] Killing the sequence process mid-run leaves a workload record; the next daemon start restores it.
- [ ] A retained `PRESS` command is ignored on broker reconnect and after resume.
- [ ] HTTP returns 401 for a bad token and 403 for an address outside the allowlist.
- [ ] Binding HTTP to `0.0.0.0` without an allowlist produces a warning in the settings page and daemon log.
- [ ] Uninstall removes HA discovery entities and the retained availability message but keeps configuration.
- [ ] Setting `PURGE_ON_UNINSTALL='yes'` removes the flash config directory as well.

## Power-loss caveat

A workload record lives in RAM. If the server loses power while suspended, the record is gone. Document to users that they must start those VMs/containers manually after such an event.

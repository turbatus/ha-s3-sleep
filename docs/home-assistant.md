# Home Assistant integration

The plugin publishes MQTT discovery by default. After saving the settings, Home Assistant should show a device named **HA S3 sleep** with a Sleep button, a listener connectivity sensor and diagnostic sensors.

Topics (with the default prefix `unraid/<hostname>`):

| Topic | Purpose | Retained |
| --- | --- | --- |
| `unraid/<hostname>/sleep/set` | Sleep command; payload `PRESS`, QoS 1 | No |
| `unraid/<hostname>/state` | JSON status | Yes |
| `unraid/<hostname>/availability` | `online` / `offline` (also Last Will) | Yes |
| `unraid/<hostname>/macs` | Interface name → MAC map | Yes |
| `homeassistant/...` | Discovery configuration | Yes |

Commands delivered with the **retain** flag are ignored, so a stale `PRESS` can never sleep the host after a restart or resume.

## Confirming discovery

1. **Settings → Devices & Services → MQTT** should show one device per Unraid host.
2. Open the device and check that the Sleep button is available.
3. Press the button once with the plugin's delay set short; the host should wake after the configured WoL setup.

The stage sensor reports `idle`, `queued`, `prechecks`, `stopping`, `spindown`, `wol`, `suspending`, `resuming`, `restoring`, `refused`, `rolling-back`, `recovering` or `testing`.

## Manual button (without discovery)

```yaml
mqtt:
  button:
    - name: "Unraid sleep"
      unique_id: unraid_sleep_button
      command_topic: "unraid/tower/sleep/set"
      payload_press: "PRESS"
      qos: 1
      retain: false
      availability:
        - topic: "unraid/tower/availability"
          payload_available: "online"
          payload_not_available: "offline"
      device:
        identifiers: ["ha-s3-sleep_tower"]
        name: "HA S3 sleep"
        manufacturer: "turbatus"
```

## State sensors if you do not use discovery

```yaml
mqtt:
  sensor:
    - name: "Unraid sleep stage"
      state_topic: "unraid/tower/state"
      value_template: "{{ value_json.stage }}"
    - name: "Unraid array state"
      state_topic: "unraid/tower/state"
      value_template: "{{ value_json.array_state }}"
    - name: "Unraid sleep duration"
      state_topic: "unraid/tower/state"
      value_template: "{{ value_json.sleep_duration_s | default(0) }}"
      unit_of_measurement: "s"
      device_class: duration
  binary_sensor:
    - name: "Unraid listener"
      state_topic: "unraid/tower/availability"
      payload_on: "online"
      payload_off: "offline"
      device_class: connectivity
```

## Sleep automation with parity and state conditions

Adapt entity IDs to your installation; the parity condition below assumes you already expose Unraid parity activity to Home Assistant.

```yaml
automation:
  - alias: "Sleep Unraid when idle"
    trigger:
      - platform: time
        at: "02:30:00"
    condition:
      - condition: state
        entity_id: binary_sensor.unraid_listener
        state: "on"
      - condition: state
        entity_id: sensor.unraid_array_state
        state: "STARTED"
      - condition: state
        entity_id: binary_sensor.unraid_parity_busy
        state: "off"
      - condition: state
        entity_id: sensor.unraid_sleep_stage
        state: "idle"
    action:
      - service: mqtt.publish
        data:
          topic: "unraid/tower/sleep/set"
          payload: "PRESS"
          qos: 1
          retain: false
```

The plugin also runs its own parity, mover and disk-write checks immediately before sleeping; the Home Assistant conditions are an early guard, not a replacement.

## Optional HTTP control

Enable the HTTP API, bind it appropriately, then use **Reveal token** on the settings page and copy the token into `secrets.yaml`:

```yaml
rest_command:
  unraid_sleep:
    url: "http://unraid.local:8765/sleep"
    method: POST
    headers:
      Authorization: "Bearer !secret unraid_http_token"
```

If Home Assistant runs on the same host, `127.0.0.1` is sufficient and safest. If it runs elsewhere, use an IP allowlist and a TLS reverse proxy; the HTTP API itself is plaintext.

Send `?force=1` or `{"force":true}` only when the matching per-check force override is enabled in the plugin settings. Unforced commands always refuse during parity/mover activity.

## Waking the host

Create a WoL switch using the MAC shown on the settings page (also published on `<prefix>/macs`):

```yaml
switch:
  - platform: wake_on_lan
    name: "Unraid"
    mac: "AA:BB:CC:DD:EE:01"
    host: "192.168.1.10"
    broadcast_address: "192.168.1.255"
```

To combine WoL with plugin availability, wrap it in a template switch:

```yaml
switch:
  - platform: template
    switches:
      unraid_power:
        friendly_name: "Unraid"
        value_template: "{{ is_state('binary_sensor.unraid_ping', 'on') }}"
        turn_on:
          service: switch.turn_on
          target:
            entity_id: switch.unraid
        turn_off:
          service: mqtt.publish
          data:
            topic: "unraid/tower/sleep/set"
            payload: "PRESS"
            qos: 1
        availability: "{{ is_state('binary_sensor.unraid_listener', 'on') }}"
```

A ping sensor gives you a second, network-level view of wake state:

```yaml
binary_sensor:
  - platform: ping
    host: "192.168.1.10"
    name: "Unraid ping"
    count: 3
    scan_interval: 30
```

## VM and Docker behaviour

Both features are off by default. When enabled:

- The saved record contains only items the plugin actually stopped; items already paused or off are never restored.
- Containers are stopped in reverse start order and started in the configured order with a gap between starts.
- Each item failure is isolated. With the default `abort` policy, a stop failure rolls everything back and refuses the sleep. With `continue` it is logged and reported but the sequence proceeds.
- Paused VMs/containers keep RAM allocated and guest clocks may drift. VM hibernate uses `virsh managedsave`, which writes guest RAM to disk.
- The `stage` sensor shows which phase is active, and `last_refusal_reason` explains a refusal in plain text.

A host that loses power while suspended cannot restore the saved state; start those VMs/containers manually.

## Broker placement warning

The MQTT broker must remain reachable while the host is asleep. Do **not** run it in a VM or Docker container that the plugin stops unless that workload is explicitly excluded and still able to answer after the host suspends. A broker that disappears with the host makes remote wake coordination impossible and marks availability `offline`.

## Troubleshooting

- **Sleep button is unavailable** — check the MQTT connection in the plugin's status panel and that the broker allows retained Last Will messages.
- **Request refused** — read `last_refusal_reason` in the state panel or the MQTT `state` topic. Common causes are parity activity, mover, or a WoL interface that could not be armed.
- **No WoL interface** — check `ethtool <iface>` for `Supports Wake-on: g`. USB adapters and bridges often do not support magic packets.
- **Host sleeps but does not wake** — confirm from another machine that the magic packet reaches the NIC's MAC, and check BIOS/UEFI WoL settings.
- **HTTP 401/403** — the token must match exactly and the source IP must be inside `HTTP_ALLOWLIST` when one is configured.

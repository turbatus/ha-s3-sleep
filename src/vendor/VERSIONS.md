# Vendored dependencies

These libraries are committed under `src/vendor/` so the plugin works offline
and never runs Composer at install time. Only the upstream runtime sources,
licences and package metadata are included; upstream tests and CI files are
not.

| Package | Version | Source | Licence |
| --- | --- | --- | --- |
| `php-mqtt/client` | 2.3.2 | https://github.com/php-mqtt/client/tree/v2.3.2 | MIT |
| `psr/log` | 3.0.2 | https://github.com/php-fig/log/tree/3.0.2 | MIT |
| `myclabs/php-enum` | 1.8.5 | https://github.com/myclabs/php-enum/tree/1.8.5 | MIT |

Upstream licence texts are kept next to each package and duplicated in
`LICENSES/`.

## Updating

1. Download the tagged release archive with `curl -L`.
2. Replace the package `src/`, `LICENSE` and `composer.json` files only.
3. Update this table and `src/lib/Version.php` if the plugin version changes.
4. Run `php tests/run.php` and the MQTT integration tests.

The vendored autoloader lives in `src/vendor/autoload.php` and is loaded by
`src/include/bootstrap.php`. `php-mqtt/client` 2.x is used with its default
MQTT 3.1 protocol and the bundled `MemoryRepository`; no Redis extension is
needed.

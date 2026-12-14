# Community Applications notes

Before submitting to Community Applications:

1. The support URL is already set to `https://github.com/turbatus/ha-s3-sleep` in `ha-s3-sleep.plg.template` and the generated `.plg`. Regenerate with `tools/build.sh` if you change it.
2. Create a GitHub release for the version in `src/lib/Version.php` and upload **the exact** `dist/ha-s3-sleep-package-<version>-x86_64-1.txz` whose SHA256 is embedded in the `.plg`.
3. The CA template should use:
   - Plugin URL: `https://raw.githubusercontent.com/turbatus/ha-s3-sleep/main/ha-s3-sleep.plg`
   - Project: `https://github.com/turbatus/ha-s3-sleep`
   - Support: `https://github.com/turbatus/ha-s3-sleep`
   - Category: `Storage:` or `System:`; icon `moon`
4. The `.plg` declares `min="7.4.0"` and also checks `/etc/unraid-version` before installing. Do not add 6.x compatibility code.
5. Only read-only Unraid API status is used, with a user-supplied key. There are no API mutations in v1.
6. Runtime dependencies are vendored under `src/vendor/` with pinned versions and licences; the build needs only PHP, `tar`, `sha256sum` and `sed`.

## Build and verification

```
php tools/make-default-cfg.php
php tools/make-icon.php
tools/build.sh 2026.12.14
```

`tools/build.sh` writes `dist/ha-s3-sleep.plg`, the `.txz`, and refreshes the repository-root `ha-s3-sleep.plg` used by raw GitHub installs. Verify that `sha256sum dist/*.txz` matches the `<SHA256>` element in the `.plg` before publishing.

The CI workflow runs the PHP test suite, lints every PHP file, runs `shellcheck` on the shell scripts, and verifies the XML and checksum of the committed artifacts.

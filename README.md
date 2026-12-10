# SEO Autopilot Connector

A small WordPress plugin that lets the H2O IT Solutions SEO tool apply approved SEO fixes to a site through one signed
endpoint. Only a short fixed list of operations is accepted, every change is logged, and every change can be undone.

- `seo-autopilot-connector/` the plugin.
- `tests/` the allowlist test vectors (`php tests/vectors-test.php`; no WordPress needed).
- `tools/build-zip.py` builds the reproducible release zip.

## Releases

Releases are built and signed on GitHub, never on a server:

1. A tag `vX.Y.Z` on a commit of `main` starts the Release workflow.
2. It builds the zip from that commit and then waits for the required reviewer of the `connector-release` environment.
3. After approval it signs the zip with the Ed25519 release key, which exists only as that environment's secret, and
   publishes the zip and its `.sig` as a GitHub release.

An installed plugin accepts an update only if it is newer than what is installed and its signature matches the public
key embedded in the plugin (`UPDATE_PUBKEY`). The signature covers `"seo-autopilot-connector\n<version>\n<sha256 of the zip>"`.
The plugin never updates itself: an update is sent only when the operator presses Update now in the SEO tool.

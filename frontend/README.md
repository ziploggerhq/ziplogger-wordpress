# Browser scripts of the ZipLogger plugin: source and exact build instructions

The plugin ships three minified scripts, built from the readable sources in this directory:

| Shipped file (`plugin/ziplogger/assets/js/`) | Built from |
| --- | --- |
| `ziplogger.min.js` | `src/entry.js` and the modules it imports, bundled with the ZipLogger browser client (`@ziplogger/browser` 0.10.0) and Google's `web-vitals` 6.2.3 |
| `ziplogger-recorder.min.js` | `src/recorder-entry.js`, which bundles rrweb's recorder (`@rrweb/record` 2.1.6). Loaded only for recorded sessions |
| `ziplogger-agents.min.js` | `src/agents-entry.js`, which bundles the actor detector of `@ziplogger/browser` (`@ziplogger/browser/actor`). Loaded only on pages where Agent Detection runs |

Everything that decides what the scripts do is in `src/`. The bundler is esbuild 0.28.2. Dependency versions are pinned exactly in `package.json` and locked, with integrity hashes, in `package-lock.json`.

## Release prerequisite: `@ziplogger/browser` 0.10.0 must be on npm

Plugin 1.3.0 is built against `@ziplogger/browser` **0.10.0** (it adds the actor detector used by Agent Detection). When 1.3.0 was prepared, 0.10.0 was **not yet published** to the npm registry (the latest there was 0.9.1). The bundles were built from a local `npm pack` of the SDK source, and `package-lock.json` records the registry address that 0.10.0 will have, with the integrity hash of that local tarball.

Before the plugin is released:

1. Publish `@ziplogger/browser` 0.10.0 to npm from the same source.
2. In `frontend/`, re-lock from the registry: `rm -rf node_modules && npm install @ziplogger/browser@0.10.0 --save-exact && npm ci`. If the registry's integrity hash differs from the one in `package-lock.json`, npm refuses to install: accept the registry's lock entry only after checking that the published package is the reviewed one.
3. `npm run build && npm test`, and check that `git status` shows no change under `plugin/ziplogger/assets/js/` (the published package must build to the same bytes).

Until then, `npm ci` from a clean checkout fails, because the registry has no 0.10.0.

## Rebuild

You need Node.js 22 (`.nvmrc`) and npm.

```bash
cd frontend
npm ci               # installs exactly what package-lock.json says
npm run build        # writes ../plugin/ziplogger/assets/js/ (the three scripts, manifest.json, THIRD-PARTY-LICENSES.txt)
npm test             # unit tests (jsdom) and checks on the built files
```

Without a local Node, the same in a container (this is how the shipped files were built):

```bash
docker run --rm -v "$PWD:/work" -w /work/frontend node:22-alpine sh -c "npm ci && npm run build"
```

## Checking that the shipped files are what this source builds

The build is deterministic: no timestamps, no absolute paths, normalised line endings. After `npm run build`, the size and SHA-256 of each script in `plugin/ziplogger/assets/js/manifest.json` must equal the ones committed in this repository, and `git status` must show no change under `plugin/ziplogger/assets/js/`.

```bash
sha256sum ../plugin/ziplogger/assets/js/*.min.js     # compare with manifest.json
```

## Licences

`plugin/ziplogger/assets/js/THIRD-PARTY-LICENSES.txt` carries the licence text of every third-party package that is inside the bundles, and the build regenerates it. The licence texts of packages that ship none are kept in `licenses/` (copied from the projects' own repositories) and are added to that file by the build. The plugin itself is GPL-2.0-or-later; `@ziplogger/browser` and rrweb are MIT, `web-vitals` is Apache-2.0.

More: [../docs/BUILD.md](../docs/BUILD.md) (the whole plugin, the ZIP, the tests).

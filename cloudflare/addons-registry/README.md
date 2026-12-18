# wpscb-addons-registry

Cloudflare Worker + R2 bucket that serves the Social Chat Buttons add-ons
(`https://addons.whitestudio.team/v1/`). The binding contract is
[`docs/addons-distribution.md`](../../docs/addons-distribution.md).

| Path | Response |
|---|---|
| `/` , `/v1/` | `{ "service": "wpscb-addons", "manifest": "<origin>/v1/manifest.json" }` |
| `/v1/manifest.json` | the manifest from R2, `{{BASE}}` replaced by `<origin>/v1/`, cached 5 minutes |
| `/v1/download/<slug>/<version>.zip` | the zip (`ETag`, `X-Content-SHA256`, immutable cache) |
| `/v1/download/<slug>/latest.zip` | `302` to the version listed in the manifest |
| `/v1/addons/<slug>` | that add-on's manifest entry |
| anything else | `404 {"error":"not_found"}`; methods other than GET/HEAD get `405` |

`X-Content-SHA256` comes from the R2 custom metadata `sha256` when it is set. `wrangler r2 object put`
cannot set custom metadata, so the Worker falls back to the `sha256` of the matching manifest entry.
The Add-on Manager always re-hashes the download and checks the Ed25519 signature itself, so this
header is informational.

The Worker sets no cookies, no CORS headers, and logs nothing (`observability` is off).

## Layout

```
src/worker.js          the Worker (ES module)
test/worker.test.mjs   unit tests with an in-memory R2 fake (no Cloudflare needed)
wrangler.toml          Worker name, R2 binding ADDONS -> bucket wpscb-addons, custom domain example
package.json           pinned wrangler
```

## Install and test

```sh
npm --prefix cloudflare/addons-registry install
node --test cloudflare/addons-registry/test/
```

## Local run (no Cloudflare account)

From the repository root:

```sh
php bin/build-addons.php                 # -> dist/addons/<slug>/<slug>-<version>.zip + manifest.json
node bin/publish-addons.mjs --local      # -> .wrangler/state (local R2 simulator)
npm --prefix cloudflare/addons-registry run dev   # http://localhost:8787/v1/manifest.json
```

`npm run dev` and `publish-addons.mjs --local` share the same state directory
(`<repo>/.wrangler/state`). WordPress in Docker reaches the Worker as
`http://host.docker.internal:8787/v1/` (see `dev/README.md`).

## First-time production setup

1. Log in: `npx wrangler login` (inside `cloudflare/addons-registry`).
2. Create the bucket once:
   `npx wrangler r2 bucket create wpscb-addons`
3. Deploy the Worker: `npm run deploy` (it is reachable at
   `https://wpscb-addons-registry.<your-subdomain>.workers.dev/v1/`).
4. Custom domain: the `whitestudio.team` zone must be on the same account. Uncomment the
   `routes` block in `wrangler.toml`:

   ```toml
   routes = [
     { pattern = "addons.whitestudio.team", custom_domain = true }
   ]
   ```

   and deploy again. Cloudflare creates the DNS record and certificate. You may then set
   `workers_dev = false` so only the custom domain answers.

## Publishing a release

```sh
php bin/build-addons.php                       # or --only=<slug> for one add-on
node bin/publish-addons.mjs --remote --dry-run # check what would be uploaded
node bin/publish-addons.mjs --remote
```

- `publish-addons.mjs` refuses to run without exactly one of `--local` or `--remote`.
- It checks that every manifest entry has its zip in `dist/addons/` with the same SHA-256 and size.
- Zips are uploaded first and `manifest.json` last, so the live manifest never points at a missing
  zip. Zip keys contain the version and are never overwritten by a new release.
- With `--remote` it first saves the live manifest to `dist/addons/backups/manifest-<time>.json`.
- The manifest is cached for 5 minutes at the edge and by clients; sites cache it for up to 6 hours
  (`wpscb_am_manifest` transient), or until "Check now" is pressed in the Add-on Manager.

Always bump the `Version:` header of an add-on before publishing it again: version URLs are
served with `Cache-Control: immutable`, so a changed zip under the same version would be cached
with the old bytes and fail the hash check.

## Signing keys

- `bin/build-addons.php` signs `"<slug>|<version>|<sha256>"` with Ed25519.
- The secret key is read from the env var `WPSCB_ADDONS_SIGNING_KEY` (base64 of the 64-byte
  secret key) or from `.keys/addons-signing.key` (git-ignored). When neither exists the script
  creates a new pair in `.keys/` (`addons-signing.key` and `addons-signing.pub`).
- Print the public key with `php bin/build-addons.php --print-public-key`. It must be baked into
  the Add-on Manager as `WPSCB_AM_PUBLIC_KEY`. The manifest's `public_key` is informational only;
  the manager never trusts it.
- Keep the production secret key out of the repository and out of shared machines: store it in a
  password manager or CI secret and pass it with `WPSCB_ADDONS_SIGNING_KEY` for release builds.
  Back it up; losing it means shipping a new manager version with a new public key.
- Key rotation: generate a new pair, release a manager version that contains the new public key
  (signed with the *old* key so existing sites accept it), wait until sites have updated, then sign
  everything with the new key.
- Do not publish a dev build (signed with a throw-away `.keys/` key) to the production bucket:
  sites with the baked-in production key will reject every package.

## Rollback

Old zips stay in the bucket, so a rollback is only a manifest change:

```sh
# re-publish a saved manifest (from dist/addons/backups/ or any older build), without zips
node bin/publish-addons.mjs --remote --manifest=dist/addons/backups/manifest-<time>.json --manifest-only
```

The zips that manifest refers to must still be in the bucket (they are, unless someone deleted
them). Sites only *downgrade* if the user installs manually: WordPress does not offer a lower version
as an update, so a rollback mainly stops a bad version from spreading. To fix sites that already
updated, publish a new, higher version.

To delete a bad zip entirely:
`npx wrangler r2 object delete wpscb-addons/addons/<slug>/<slug>-<version>.zip --remote`
(do this only after the manifest no longer lists it).

## Worker rollback

`npx wrangler deployments list` and `npx wrangler rollback <deployment-id>` restore an earlier
Worker version; the bucket is not affected.

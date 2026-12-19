# Add-on distribution via Cloudflare (contract)

Status: binding contract for the add-on system. Every part (core, add-ons, Add-on Manager,
Cloudflare registry, dev harness) must follow the names and shapes below exactly.

## Why it is split this way

WordPress.org guideline 8 forbids a plugin hosted on WordPress.org from installing or updating code
from any other server. Therefore:

| Piece | Where it is distributed | May download/install code? |
|---|---|---|
| **Core** `social-chat-buttons` | WordPress.org (and GitHub) | **No.** Only links to downloads and activates plugins that are already installed. Makes **no** HTTP request to Cloudflare. |
| **Add-on Manager** `wpscb-addon-manager` | Cloudflare only | **Yes**: one-click install and updates for add-ons from the Cloudflare registry, verified by SHA-256 plus an Ed25519 signature. |
| **Add-ons**, e.g. `wpscb-telegram` | Cloudflare only (R2 bucket) | n/a |

Zip files live **only** in the Cloudflare R2 bucket. The repository keeps add-on *sources* under
`addons/` and a build script; built zips go to `dist/` (git-ignored) and are uploaded to R2.

Core ships the catalog statically (no remote request). When the Add-on Manager is active it merges
the live manifest into the catalog and turns "Download" buttons into one-click "Install"/"Update".

## Repository layout

```
addons/
  wpscb-telegram/                 Telegram channel add-on (moved out of core)
    wpscb-telegram.php            plugin main file
    includes/class-wpscb-channel-telegram.php
    assets/admin-telegram.js      Telegram tab for the core Add-ons screen
    uninstall.php
    readme.txt
  wpscb-addon-manager/            one-click installer/updater
    wpscb-addon-manager.php
    includes/...
    assets/...
    readme.txt
cloudflare/
  addons-registry/                Worker that serves the manifest and the zips from R2
    src/worker.js
    wrangler.toml
    package.json                  (devDependency: wrangler)
    README.md
  telegram-relay/                 (unchanged)
bin/
  build-addons.php                builds zips, signs them, writes dist/addons/manifest.json
  publish-addons.mjs              uploads dist/addons/** to R2 with wrangler (--local or --remote)
dev/
  mock-telegram/server.mjs        fake Telegram Bot API for end-to-end tests
```

`addons/`, `bin/`, `dist/`, `.keys/` are excluded from the core build (`.distignore`). `dist/` and
`.keys/` are git-ignored.

## Plugin identities

| Add-on | Slug / folder | Main file | Module key | Version |
|---|---|---|---|---|
| Telegram | `wpscb-telegram` | `wpscb-telegram/wpscb-telegram.php` | `telegram` | 1.0.0 |
| Add-on Manager | `wpscb-addon-manager` | `wpscb-addon-manager/wpscb-addon-manager.php` | – (kind `manager`) | 1.0.0 |

Every add-on header contains:

```
Requires Plugins: social-chat-buttons          (add-ons only, not the manager)
Update URI: https://addons.whitestudio.team/v1/
Requires at least: 5.6
Requires PHP: 7.4
Text Domain: <slug>
```

`Update URI` prevents WordPress.org from ever offering an unrelated plugin with the same slug as an
update. The manager answers updates for exactly this Update URI.

## Registry base URL

- Constant `WPSCB_ADDONS_URL`, default `https://addons.whitestudio.team/v1/` (trailing slash).
  The site owner may override it in `wp-config.php`, e.g. for local testing:
  `define( 'WPSCB_ADDONS_URL', 'http://host.docker.internal:8787/v1/' );`
- Core defines the default with `if ( ! defined( 'WPSCB_ADDONS_URL' ) )` inside `wpscb.php`, and the
  manager does the same, so whichever loads first wins and both agree.
- Filter `wpscb_addons_url` (string $url).

## Cloudflare registry (Worker + R2)

R2 bucket binding `ADDONS` (bucket name `wpscb-addons`). Object keys:

- `manifest.json`
- `addons/<slug>/<slug>-<version>.zip`

Worker routes (all GET and HEAD; anything else returns 405):

| Path | Response |
|---|---|
| `/v1/manifest.json` | the manifest from R2, `application/json`, `Cache-Control: public, max-age=300` |
| `/v1/download/<slug>/<version>.zip` | the zip, `application/zip`, `Content-Disposition: attachment; filename="<slug>-<version>.zip"`, `Cache-Control: public, max-age=31536000, immutable`, `ETag`, `X-Content-SHA256` (from R2 custom metadata `sha256`) |
| `/v1/download/<slug>/latest.zip` | `302` to the current version's URL (read from the manifest) |
| `/v1/addons/<slug>` | JSON: that add-on's manifest entry |
| `/` or `/v1/` | small JSON `{ "service": "wpscb-addons", "manifest": "<abs url>/v1/manifest.json" }` |
| anything else | `404` JSON `{ "error": "not_found" }` |

Rules:

- Slug `^[a-z0-9-]{3,64}$` and version `^\d+\.\d+\.\d+([-.][0-9A-Za-z.-]+)?$`; anything else is a 404.
- No cookies, no logging of IPs, no CORS headers needed.
- Absolute URLs in the manifest are produced by the build script with the configured public base URL.
  The Worker also rewrites `{{BASE}}` in the manifest to the request origin plus `/v1/`, so the same
  manifest works locally (`http://localhost:8787/v1/`) and in production.
  **The build script writes `{{BASE}}`.**

## Manifest schema (`manifest.json`)

```json
{
  "schema": 1,
  "generated": "2026-12-13T10:00:00Z",
  "public_key": "<base64 Ed25519 public key>",
  "addons": [
    {
      "slug": "wpscb-telegram",
      "kind": "addon",
      "module": "telegram",
      "plugin": "wpscb-telegram/wpscb-telegram.php",
      "name": "Telegram",
      "description": "…",
      "version": "1.0.0",
      "requires_core": "2.0.0",
      "requires_wp": "5.6",
      "requires_php": "7.4",
      "tested": "7.2",
      "released": "2026-12-13",
      "changelog": "<p>…</p>",
      "download_url": "{{BASE}}download/wpscb-telegram/1.0.0.zip",
      "sha256": "<64 hex>",
      "signature": "<base64 Ed25519 signature>",
      "size": 12345
    }
  ]
}
```

- `kind` is `addon` or `manager`. The manager is listed so it can update itself.
- The signature is detached Ed25519 (`sodium_crypto_sign_detached`) over the UTF-8 string
  `"<slug>|<version>|<sha256>"`.
- The private key lives outside the repository. `bin/build-addons.php` reads it from the env var
  `WPSCB_ADDONS_SIGNING_KEY` (base64 secret key) or the file `.keys/addons-signing.key` (git-ignored),
  and creates that file with a new key pair when neither exists.
- The public key is baked into the manager as `WPSCB_AM_PUBLIC_KEY`. A site may override it with a
  `wp-config.php` constant of the same name; this is for dev only and is documented as such.
- The manager rejects a package when the signature does not verify against the baked-in or override
  key. It **never** trusts `public_key` from the manifest; that field is informational only.

## Core changes (social-chat-buttons)

1. The Telegram channel PHP is removed from core (moved to the add-on). Core no longer requires it.
2. The `telegram` module definition is **not** in core's list. The catalog (below) describes it.
3. New class `WPSCB_Addons_Catalog` in `includes/chat/class-wpscb-chat-addons.php`:
   - `static catalog()` returns the static list of remote add-ons:
     `[ 'telegram' => [ slug, plugin, name, description, module, download_url => WPSCB_ADDONS_URL . 'download/wpscb-telegram/latest.zip', details_url ] ]`
     and is passed through the filter `wpscb_addons_catalog`. The manager uses that filter to add
     `latest_version` and `update_available` and to add new add-ons from the manifest.
   - For each entry it computes `installed` (`file_exists( WP_PLUGIN_DIR . '/' . plugin )`),
     `active` (`is_plugin_active`), and `version` (installed version via `get_plugins()`).
   - `installer_available()` returns `(bool) apply_filters( 'wpscb_addon_installer_available', false )`.
     The manager returns true.
4. `GET wpscb/v1/admin/modules` returns, for every item, the existing fields plus:
   `source` (`"bundled"` | `"remote"`), `installed` (bool), `active` (bool), `plugin` (string|null),
   `version` (string|null), `latest_version` (string|null), `update_available` (bool),
   `download_url` (string|null). Remote add-ons that are installed and active register their module
   through the existing `wpscb_modules` filter, so they also get the normal `enabled`/`status` fields.
   Remote add-ons that are not active are still listed, with `enabled: false` and
   `status: "not_installed"` or `"inactive"`.
   The response also has a top-level `installer` object:
   `{ "available": bool, "rest_namespace": "wpscb-am/v1" | null, "manager_download_url": WPSCB_ADDONS_URL . 'download/wpscb-addon-manager/latest.zip' }`.
5. `POST wpscb/v1/admin/addons/activate` `{ key }` requires `activate_plugins`. It activates the
   already-installed plugin with `activate_plugin()` and returns the module item. Core never installs.
6. Uninstalling core keeps its current behaviour. The Telegram add-on's own `uninstall.php` cleans up
   Telegram data (`wpscb_telegram` option, `wpscb_tg_retry` hook, deleteWebhook).
7. Agents screen: the Telegram username and ID fields are shown only when
   `WPSCB_CHAT_ADMIN.telegramAvailable` is true (the telegram module is registered).
8. readme.txt: replace the Telegram text in "External services" with a short note that Telegram
   support is an optional add-on, and add an "Add-ons" FAQ entry explaining that add-ons are
   downloaded from addons.whitestudio.team (Cloudflare) and installed by the user, not by this plugin.

## Admin JS extension API (core admin-chat.js)

Core exposes a registry so add-ons can contribute tabs to the Add-ons screen without core knowing
about them:

```js
window.WPSCB_CHAT_ADMIN_TABS = window.WPSCB_CHAT_ADMIN_TABS || [];
// An add-on pushes { key, label, aliases?: [], render: function ( panel, kit ) { return { onShow?, onHide? } } }
```

Core reads the array **when AddonsApp starts**. Add-on scripts must therefore load before
`wpscb-admin-chat`: they are enqueued on `admin_enqueue_scripts` with priority 5 and core declares no
dependency on them. Core's `admin-chat.js` must also tolerate late pushes by wrapping `push` so a tab
pushed after start-up is added live.

`kit` (also on `window.WPSCB_CHAT_ADMIN_KIT`) exposes the existing helpers:
`{ h, api, __, sprintf, fmt, clear, replaceContent, pill, toast, confirmDialog, uid, moduleOffNotice( key, container ), findModule( key ), onModulesChange( fn ), reloadModules(), goTab( key ), cfg }`.
These are the names already used inside admin-chat.js. If a helper has another name, expose it under
the name above as an alias.

The Telegram tab code moves from core `admin-chat.js` into `addons/wpscb-telegram/assets/admin-telegram.js`
and uses only `kit`. Core keeps the "Live chat settings" and "Email" tabs.

## Add-ons tab UI states (core ModulesTab)

| State | Card shows |
|---|---|
| bundled module | on/off switch (unchanged) |
| remote, not installed, no manager | "Download (.zip)" button linking to `download_url`, help text "Then upload it in Plugins → Add New → Upload Plugin", plus a link "Get one-click install: Add-on Manager (.zip)" linking to `installer.manager_download_url` |
| remote, not installed, manager active | "Install" primary button that calls `POST wpscb-am/v1/install { slug }`, then reloads the modules |
| remote, installed, inactive | "Activate" button that calls `POST wpscb/v1/admin/addons/activate` |
| remote, active | the normal on/off switch, the version badge, and "Update to x.y.z" when `update_available` and the manager is present (`POST wpscb-am/v1/update { slug }`) |

All states must work on mobile (360px) and in RTL.

## Add-on Manager (wpscb-addon-manager)

- REST namespace `wpscb-am/v1`, capability `install_plugins` (or `update_plugins` for updates):
  - `GET catalog` returns `{ addons: [ManifestEntry + installed, active, installed_version, update_available] , fetched_at, error }`
  - `POST install { slug }` returns `{ ok: true, slug, version, activated: bool }` or a WP_Error.
  - `POST update { slug }` has the same shape.
  - `POST refresh` re-fetches the manifest and returns the catalog.
- Manifest fetch: `wp_safe_remote_get( WPSCB_ADDONS_URL . 'manifest.json', timeout 10 )`, cached in the
  site transient `wpscb_am_manifest` for 6h. A failure is cached for 10 minutes and returned as `error`.
  For local dev, `wp_safe_remote_get` rejects `host.docker.internal` (a private IP), so use
  `wp_remote_get` when the host is that of `WPSCB_ADDONS_URL`, which the admin controls.
- Install flow:
  1. find the manifest entry
  2. check requires_core, requires_wp and requires_php
  3. `download_url()` to a temp file
  4. verify `hash_file('sha256')` against `sha256`
  5. verify the Ed25519 signature
  6. `Plugin_Upgrader( new WP_Ajax_Upgrader_Skin() )->install( $tmpfile )`
  7. `activate_plugin()`
  8. delete the temp file
  9. return the result

  Refuse when the destination folder already exists (that case is "update"). Every error message is
  translatable and human-readable.
- Updates:
  - Filter `pre_set_site_transient_update_plugins`: for every installed plugin whose `Update URI`
    header equals the registry URL, add a response object with `package` set to the download URL.
    WordPress ≥ 5.8 also offers the `update_plugins_{hostname}` filter; use it when available, with the
    transient filter as the fallback.
  - Filter `upgrader_pre_download`: when the package URL starts with the registry URL, download it
    yourself, verify the hash and signature, and return the local path or a WP_Error.
  - Filter `plugins_api` for the "View details" modal, using the manifest fields.
- Hooks into core:
  - `add_filter( 'wpscb_addon_installer_available', '__return_true' )`
  - `add_filter( 'wpscb_addons_catalog', ... )` adds `latest_version`, `update_available` and new
    add-ons from the manifest.
- Admin: no separate menu. It adds a "Registry" status line to core's Add-ons tab through the JS kit
  (an optional tab "Add-on Manager" registered through `WPSCB_CHAT_ADMIN_TABS`, showing the registry
  URL, last fetch, a "Check now" button and the catalog table). Also a plugin row action
  "Check for add-on updates".
- When core is missing, show a notice and do nothing else.
- uninstall.php deletes `wpscb_am_manifest` and its own options.

## Telegram add-on (wpscb-telegram)

- On `plugins_loaded` (priority 20): if `WPSCB_Chat` is not loaded, show an admin notice
  ("Social Chat Buttons 2.0+ is required") and stop.
- Otherwise it requires its channel class (the code moved verbatim from core, then adapted only where
  needed), instantiates it, and registers the `telegram` module through
  `add_filter( 'wpscb_modules', ... )` with the same definition core used to have
  (`requires: ['live_chat']`, `settings_tab: 'telegram'`, `default: false`).
- On activation, when it was previously configured, it keeps the stored `wpscb_telegram` option
  (backwards compatible with the 2.0 data).
- Enqueues `assets/admin-telegram.js` on the core Add-ons screen (`social-chat_page_wpscb_addons` or
  whatever hook suffix core uses; detect it with `$_GET['page'] === 'wpscb_addons'`), at priority 5,
  with `wp-i18n` as its dependency, and with `wp_set_script_translations`.
- Filters `WPSCB_CHAT_ADMIN` through the new core filter `wpscb_chat_admin_config` (core must add this
  filter around its localize array) to set `telegramAvailable: true`.
- The Cloudflare Telegram relay docs stay in core's `cloudflare/telegram-relay/`. The add-on README
  links to it.

## Dev / E2E harness

- `dev/docker-compose.yml`: the WordPress service gets `extra_hosts: ["host.docker.internal:host-gateway"]`
  and a `WORDPRESS_CONFIG_EXTRA` that defines `WPSCB_ADDONS_URL` as
  `http://host.docker.internal:8787/v1/` and `WPSCB_AM_PUBLIC_KEY` from the env var
  `WPSCB_AM_PUBLIC_KEY` (empty means the baked-in key).
- `dev/mock-telegram/server.mjs` is a dependency-free Node server on port 8081 that implements the Bot
  API subset the add-on uses:
  - Bot API methods: getMe, setWebhook, deleteWebhook, getWebhookInfo, getUpdates (long-poll aware),
    sendMessage, editMessageText, editMessageReplyMarkup, createForumTopic, editForumTopic,
    closeForumTopic, reopenForumTopic, answerCallbackQuery, getChat
  - Control endpoints for tests:
    - `POST /_control/agent-message { chat_id, thread_id?, reply_to_message_id?, text, from? }` queues an update
    - `POST /_control/callback { data, message_id, chat_id, thread_id? }` queues a callback_query
    - `GET /_control/log` lists every call the bot made
    - `POST /_control/reset`
  - It accepts any token of the form `<digits>:<35 chars>` and serves `/bot<token>/<method>`.
- `dev/README.md` documents the full local add-on flow: start the stack → `npm --prefix
  cloudflare/addons-registry install` → `php bin/build-addons.php` → `node bin/publish-addons.mjs
  --local` → `npx wrangler dev` → install the Add-on Manager zip in WP → one-click install of Telegram.

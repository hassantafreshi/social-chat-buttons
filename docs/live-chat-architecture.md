# Live Chat — Architecture & API Contract (v2.0)

Status: approved R&D proposal, implementation in progress on `feature/live-chat`.

## Goals
- Visitors chat **inside the site**; the support team answers from the **wp-admin Inbox**, or from
  **Telegram** (group with forum topics, or a private chat with the bot) with the optional Telegram
  add-on (`addons/wpscb-telegram`, distributed from Cloudflare — see `docs/addons-distribution.md`).
- Agents have **weekly schedules, per-agent timezone and exceptions** (holidays). Availability is
  computed **on the server**.
- Offline / no-reply fallback: leave a message (email), or continue on WhatsApp (`wa.me` hand-off).
- 100% free, WordPress.org compliant: bundled channels are **modules** with an on/off switch.
  Guideline 8 forbids installing code from non-.org servers, so core never downloads code: optional
  add-ons (Telegram) are separate plugins the site owner downloads from the add-on registry
  (`WPSCB_ADDONS_URL`, default `https://addons.whitestudio.team/v1/`) and installs, or installs with
  the optional Add-on Manager. Core only **links** to the registry and makes no request to it.
  Cloudflare is also used as an **optional, self-deployed relay** for hosts that cannot reach
  `api.telegram.org`.

## Code layout
```
includes/chat/
  class-wpscb-chat.php            bootstrap: loads modules, caps, cron, privacy
  class-wpscb-chat-db.php         custom tables + migrations
  class-wpscb-chat-settings.php   chat settings (option wpscb_chat_settings)
  class-wpscb-chat-modules.php    module registry (option wpscb_modules, filter wpscb_modules)
  class-wpscb-chat-addons.php     WPSCB_Addons_Catalog: static catalog of remote add-ons + activation
  class-wpscb-chat-schedule.php   availability engine (pure logic, unit-tested)
  class-wpscb-chat-agents.php     agents repository
  class-wpscb-chat-service.php    conversation/message orchestration + routing
  class-wpscb-chat-rest.php       REST routes (namespace wpscb/v1)
  class-wpscb-chat-privacy.php    exporter / eraser / retention purge / policy text
  class-wpscb-chat-crypto.php     secret encryption at rest + visitor token helpers
  channels/class-wpscb-channel-email.php
addons/wpscb-telegram/          Telegram channel add-on (separate plugin; not in the core build)
addons/wpscb-addon-manager/     optional one-click installer/updater (separate plugin)
assets/js/chat.js      visitor chat bundle, lazy-loaded on first interaction
assets/css/chat.css
assets/js/admin-chat.js  Inbox, Agents & Schedules, Add-ons screen + tab registry for add-ons (wp-i18n + wp-api-fetch)
assets/css/admin-chat.css
cloudflare/telegram-relay/  optional self-deployed Worker (transparent api.telegram.org proxy)
tests/                  dependency-free PHP tests (php tests/run.php)
```

## Database (prefix `{$wpdb->prefix}wpscb_`)
- `conversations`: id, uuid, visitor_hash (sha256 of visitor token), visitor_name, visitor_email,
  status (`open|closed|spam`), assigned_agent_id, tg_thread_id, tg_root_message_id, page_url,
  locale, consent_at, ip_hash, unread_admin, last_visitor_at, last_agent_at, created_at, updated_at
- `messages`: id, conversation_id, sender (`visitor|agent|system`), agent_id, author, body,
  channel (`web|telegram|admin|email`), external_id, created_at
- `agents`: id, name, email, photo_id, wp_user_id, telegram_user_id, telegram_username, timezone,
  schedule (json), exceptions (json), departments (json), active, paused, sort, rr_last_at,
  created_at, updated_at

All times are stored as UTC `DATETIME`; the API returns ISO-8601 UTC strings (`2026-12-12T10:00:00Z`).

## Visitor authentication (page-cache safe)
- No nonces or cookies on the front end. The chat bundle generates a random 32-byte token
  (64 hex chars) with `crypto.getRandomValues`, keeps it in `localStorage` (`wpscb_visitor`), and
  sends it in header **`X-WPSCB-Visitor`**. The server stores only `sha256(token)`.
- Abuse controls: honeypot field `hp` (must be empty), `t` = ms the form was visible (< 1500 → reject),
  per-IP and per-token rate limit (429 with `{code:"rate_limited"}`), max 2000 chars per message,
  max 5 links per message, WP disallowed-keys list.

## REST API — namespace `wpscb/v1`

### Message object
```json
{ "id": 12, "sender": "visitor|agent|system", "author": "Sara" , "text": "Hi", "created_at": "2026-12-12T10:00:00Z" }
```
`author` is null for visitor messages. `text` is plain text (client must escape).

### Visitor endpoints (header `X-WPSCB-Visitor` required except `status`)
| Method | Route | Body / query | Response |
|---|---|---|---|
| GET | `/chat/status` | – | `{online:bool, agents:[{name,photo}], next_online:ISO|null, reply_time_text:string}` |
| GET | `/chat/conversation` | – | `{conversation:null|Conv, messages:[Message]}` |
| POST | `/chat/messages` | `{text, name?, email?, consent?:bool, page_url?, locale?, hp?, t?}` | `{conversation:Conv, message:Message}` (creates a conversation when none is open) |
| GET | `/chat/messages` | `?after=<id>` | `{messages:[Message], conversation:Conv}` |
| POST | `/chat/close` | – | `{ok:true}` |
| POST | `/chat/contact` | `{email}` | `{ok:true}` (visitor leaves/corrects an email mid-conversation) |
| POST | `/chat/transcript` | `{email}` | `{ok:true}` |

`Conv` = `{ id:"uuid", status:"open|closed", agent:{name,photo}|null, online:bool, created_at }`.
Errors: `{code, message, data:{status}}` (standard WP_Error JSON). Codes: `invalid_token`,
`rate_limited`, `spam`, `empty_message`, `too_long`, `invalid_email`, `consent_required`,
`email_required`, `chat_disabled`, `no_conversation`.

### Admin endpoints (cookie auth, `X-WP-Nonce` via `wp.apiFetch`)
Inbox routes (`/admin/conversations*`) need capability `wpscb_answer_chats` (granted to administrators); everything else, including `/admin/agents` and `/admin/presence`, needs `manage_options`.
`GET /chat/messages` returns `404 no_conversation` when the visitor has no conversation any more (deleted / purged); conversations marked as spam are shown to the visitor as `closed`, and that visitor cannot open a new one.

| Method | Route | Notes |
|---|---|---|
| GET | `/admin/conversations` | `?status=open|closed|spam|all&search=&page=` → `{items:[ConvRow], total, pages}` |
| GET | `/admin/conversations/{id}` | → `{conversation:ConvFull, messages:[Message]}` (marks read) |
| GET | `/admin/conversations/{id}/messages` | `?after=` → `{messages}` |
| POST | `/admin/conversations/{id}/reply` | `{text}` → `{message}` |
| POST | `/admin/conversations/{id}` | `{status?, assigned_agent_id?}` → `{conversation}` |
| GET | `/admin/agents` | → `{items:[Agent]}` |
| POST | `/admin/agents` | create → `{agent}` |
| POST | `/admin/agents/{id}` | update → `{agent}` |
| DELETE | `/admin/agents/{id}` | → `{deleted:true}` |
| GET | `/admin/presence` | → `{online:[{id,name,until}], offline:[{id,name,next_online}]}` |
| GET | `/admin/modules` | → `{items:[Module], installer:Installer}` |
| POST | `/admin/modules/{key}` | `{enabled}` → `{module}` |
| POST | `/admin/addons/activate` | `{key}` → `{module}`; capability `activate_plugins`; activates an already installed add-on (core never installs) |
| GET/POST | `/admin/settings/chat` | ChatSettings |
| POST | `/admin/channels/email/test` | → `{ok, message}` |

Registered by the **Telegram add-on** (same namespace, unchanged shapes):

| Method | Route | Notes |
|---|---|---|
| GET/POST | `/admin/channels/telegram` | TelegramState / `{token?, mode?, update_mode?, api_base?}` |
| POST | `/admin/channels/telegram/test` | → `{ok, message}` (sends a test message to the linked chat) |
| POST | `/admin/channels/telegram/disconnect` | → TelegramState |
| POST | `/telegram/webhook` | Telegram → site, header `X-Telegram-Bot-Api-Secret-Token` |

```
ConvRow  = {id, uuid, status, visitor_name, visitor_email, assigned_agent:{id,name}|null,
            last_message:{text,sender,created_at}|null, unread:int, page_url, updated_at, created_at}
ConvFull = ConvRow + {locale, consent_at, last_visitor_at, last_agent_at, tg_linked:bool}
Agent    = {id, name, email, photo_id, photo_url, wp_user_id, telegram_user_id, telegram_username,
            timezone, schedule:{mon:[{start:"09:00",end:"17:00"}],...,sun:[]},
            exceptions:[{from:"2026-12-24", to:"2026-12-26", slots:[]}],   // empty slots = day off
            departments:[string], active:bool, paused:bool,
            online_now:bool, next_change:ISO|null}                          // read-only
Module   = {key, name, description, enabled, configured,
            status:"ok|error|not_configured|disabled|not_installed|inactive",
            status_text, requires:[key], settings_tab,
            source:"bundled|remote", registered:bool, installed:bool, active:bool,
            plugin:string|null, version:string|null, latest_version:string|null,
            update_available:bool, download_url:string|null,
            slug?, details_url?}                                   // slug/details_url: remote only
Installer = {available:bool, rest_namespace:"wpscb-am/v1"|null, manager_download_url}
ChatSettings = {header_title, greeting, away_text, offline_text, reply_time_text,
            timeout_minutes:int, prechat_form:"off|optional|required", require_email_offline:bool,
            consent_text, privacy_url, retention_days:int, routing:"broadcast|round_robin",
            fallback_channel:"none|whatsapp|email", fallback_whatsapp:string, notify_email:string}
TelegramState = {configured, bot_username, mode:"group|private", chat_id, chat_title, linked,
            link_code, update_mode:"webhook|polling", api_base, webhook_url, webhook_ok, last_error}
```
The bot token is write-only: it is never returned by the API.

### Modules (keys)
Bundled: `live_chat` (core of the feature), `email` (requires live_chat), `whatsapp_handoff`
(requires live_chat; fallback button only). Remote add-ons register their module through the
`wpscb_modules` filter when active: `telegram` (requires live_chat, add-on `wpscb-telegram`).
Planned: `bale`, `whatsapp_cloud`.

### Add-ons (core side)
- `WPSCB_Addons_Catalog::catalog()` (filter `wpscb_addons_catalog`) lists remote add-ons;
  `installer_available()` reads `wpscb_addon_installer_available` (true when the Add-on Manager is
  active). Registry URL: constant `WPSCB_ADDONS_URL`, filter `wpscb_addons_url`.
- Admin config: `WPSCB_CHAT_ADMIN` is filtered by `wpscb_chat_admin_config` ($config, $page).
  `telegramAvailable` (default: the `telegram` module is registered) shows the agents' Telegram
  fields. Also `canActivate`, `canInstall`, `pluginUploadUrl`.
- Admin JS extension API: add-ons push `{ key, label, aliases?, render( panel, kit ) }` to
  `window.WPSCB_CHAT_ADMIN_TABS` before `wpscb-admin-chat` loads (late pushes are added live);
  `window.WPSCB_CHAT_ADMIN_KIT` exposes `h, api, __, sprintf, fmt, clear, replaceContent, pill, toast,
  confirmDialog, uid, moduleOffNotice, findModule, onModulesChange, reloadModules, goTab, cfg` plus
  optional extras (`button, setBusy, notice, spinner, switchControl, createPoller, errMsg, …`).

## Front-end integration
`front.js` stays the small loader. When `WPSCB_FRONT.chat.enabled` is true it adds a pinned
**"Chat with us"** card at the top of the popup (and an extra icon in Direct mode). On
hover/focus/pointerdown it preloads `chat.js` + `chat.css`; on click it calls
`window.WPSCB_CHAT.mount(container, options)`. **No network request is made before the visitor
interacts.**

```js
WPSCB_FRONT.chat = {
  enabled: true,
  restUrl: "https://example.com/wp-json/wpscb/v1/",
  scriptUrl: ".../assets/js/chat.js?ver=", styleUrl: ".../assets/css/chat.css?ver=",
  settings: { header_title, greeting, away_text, offline_text, reply_time_text,
              timeout_minutes, prechat_form, require_email_offline, consent_text, privacy_url,
              fallback: { type: "none|whatsapp|email", url: "https://wa.me/...", label } },
  i18n: { ... see class-wpscb-frontend.php ... }
}
```
Polling: 3 s while the panel is open and a reply is awaited, backing off to 10 s / 30 s when idle,
paused when the tab is hidden or the panel is closed.

## Telegram channel (add-on `wpscb-telegram`)
- Lives in `addons/wpscb-telegram`; core keeps the data model (agent `telegram_*` fields,
  conversation `tg_*` columns) and the generic hooks it uses (`wpscb_chat_message_created`,
  `wpscb_chat_visitor_poll`, `wpscb_chat_minutely`, `wpscb_module_status`, …).
- Setup: paste BotFather token → `getMe` → choose **Group (team)** or **Direct (solo)** → the
  wizard shows a one-time code; send `/link CODE` in the group (bot is admin with *Manage Topics*)
  or in the private chat with the bot.
- Each conversation gets a forum topic (`createForumTopic`) named `#<id> · <visitor>`; agents
  simply write in the topic. Without topics the bot falls back to reply-to routing (`#<id>` prefix).
- Inline buttons on the first message: **Claim** and **Close**. `/close` inside a topic also closes.
- Update modes: **webhook** (`/wp-json/wpscb/v1/telegram/webhook`, secret header) or **polling**
  (`getUpdates`, run from WP-Cron every minute and opportunistically when visitors poll).
- `api_base` is configurable (default `https://api.telegram.org`) so a self-deployed Cloudflare
  Worker (see `cloudflare/telegram-relay`) can be used on hosts where Telegram is blocked.

## Privacy
- Personal-data exporter/eraser keyed by visitor email, retention purge (daily cron), privacy
  policy text via `wp_add_privacy_policy_content`, consent timestamp stored per conversation,
  IPs stored only as salted hashes.
- Core contacts no external service for the chat. The Telegram add-on (and its optional relay)
  documents its own external services and only contacts them after the admin configures them.
  Core makes no request to the add-on registry; it only links to it.

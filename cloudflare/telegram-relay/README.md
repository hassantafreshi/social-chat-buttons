# Telegram relay (optional Cloudflare Worker)

A small, self-deployed reverse proxy for the Telegram Bot API, for the **Telegram channel of the
Social Chat Buttons live chat**. You only need it if your WordPress server **cannot reach
`api.telegram.org`**, for example because the hosting company or the country where the server sits
blocks Telegram. If `getMe` works in the plugin's Telegram wizard without it, do not use it.

## Privacy

- The Worker runs on **your own** Cloudflare account. Chat messages pass through your Worker
  between your site and Telegram. **Nothing is sent to the plugin author** or any other third party.
- The script does not log or store request bodies, tokens or messages. `wrangler.toml` turns
  Workers observability logs off because request URLs contain the bot token.
- Cloudflare itself processes the traffic as your infrastructure provider (see Cloudflare's privacy
  policy). Mention it in your site's privacy policy if you use the relay.

## Deploy (free Cloudflare account)

1. Create a free account at <https://dash.cloudflare.com/sign-up> (if you do not have one).
2. Install Node.js 18+ and run, from this folder:

   ```sh
   cd cloudflare/telegram-relay
   npx wrangler login
   npx wrangler deploy
   ```

   Wrangler prints the URL, e.g. `https://scb-telegram-relay.<your-subdomain>.workers.dev`.
3. **Restrict it to your bot (recommended).** Your bot id is the number before `:` in the token
   (`123456789:AA...` -> `123456789`). Either uncomment `[vars]` in `wrangler.toml` and deploy
   again, or set it in the dashboard: *Workers & Pages -> scb-telegram-relay -> Settings ->
   Variables and Secrets*:

   | Variable | Required | Meaning |
   |---|---|---|
   | `ALLOWED_BOT_IDS` | recommended | Comma-separated bot ids. Other bots get `403`, so strangers cannot use your relay or your quota. |
   | `ALLOWED_TARGET_HOSTS` | only for webhook forwarding | Comma-separated hosts (e.g. `www.example.com`) that `/hook/` may forward to. Empty = `/hook/` disabled. |
   | `RELAY_KEY` | optional | If set, every Bot API call must send header `X-Relay-Key: <value>`. **The plugin does not send this header yet**, so setting it will break the plugin for now; use `ALLOWED_BOT_IDS` instead. Store it with `npx wrangler secret put RELAY_KEY`. |

4. **Custom domain (if `*.workers.dev` is filtered in your server's country).** Add a domain you own
   to Cloudflare, then *Worker -> Settings -> Domains & Routes -> Add -> Custom domain* (or use the
   `routes` example in `wrangler.toml`), e.g. `https://tg-relay.example.com`.

Free plan limit: **100,000 requests per day** per account. Polling mode uses roughly one
`getUpdates` call per minute from WP-Cron plus calls while visitors chat, which is far below that.

## Use it in the plugin

1. WordPress admin -> Social Chat Buttons -> Telegram -> **Advanced** -> **API base**:
   `https://<your-worker-domain>` (no trailing path, no token).
2. Select **Polling** as the update mode (recommended with a relay), then run the wizard as usual.

How it works: the plugin calls `https://<worker>/bot<TOKEN>/<method>` exactly like it would call
`https://api.telegram.org/bot<TOKEN>/<method>`. Method, body and `Content-Type` are forwarded
unchanged; file downloads (`/file/bot<TOKEN>/<path>`) work the same way.

### Webhook mode via the relay (advanced)

Use this only if Telegram cannot deliver webhooks to your site directly but Cloudflare can.

1. Set `ALLOWED_TARGET_HOSTS` to your site's host (e.g. `www.example.com`).
2. Take your site's webhook URL (`https://www.example.com/wp-json/wpscb/v1/telegram/webhook`) and
   encode it as base64url (no padding needed):

   ```sh
   node -e "console.log(Buffer.from(process.argv[1]).toString('base64url'))" "https://www.example.com/wp-json/wpscb/v1/telegram/webhook"
   ```

3. Register `https://<worker>/hook/<encoded>` as the bot's webhook URL, with the same
   `secret_token` the plugin uses. The Worker forwards the update body and the
   `X-Telegram-Bot-Api-Secret-Token` header to your site, only to `https://` targets whose host is in
   `ALLOWED_TARGET_HOSTS`. Redirects are not followed. The plugin does not register this URL
   automatically yet, so polling mode is the simpler choice.

## Responses

- Errors from the relay itself use the Bot API shape, e.g.
  `{"ok":false,"error_code":403,"description":"Forbidden: ..."}`, so the plugin can show them.
- `GET /` or `/health` returns `ok` (useful to test whether the domain is reachable from your server:
  `curl https://<worker>/health`).

---

## راهنمای کوتاه فارسی

این Worker یک پراکسی ساده برای API ربات تلگرام است، برای هاست‌هایی که به `api.telegram.org`
دسترسی ندارند (مثلاً سرورهای داخل ایران).

- آن را روی **حساب رایگان Cloudflare خودتان** نصب کنید: در همین پوشه `npx wrangler login` و سپس
  `npx wrangler deploy`.
- حتماً متغیر `ALLOWED_BOT_IDS` را برابر شناسهٔ عددی ربات خود (عدد قبل از `:` در توکن) قرار دهید تا
  دیگران نتوانند از رله‌ی شما استفاده کنند.
- اگر دامنهٔ `workers.dev` در کشور سرور شما فیلتر است، یک **دامنهٔ اختصاصی** (Custom domain) به Worker
  وصل کنید.
- در افزونه: تلگرام ← پیشرفته ← فیلد **API base** را `https://<دامنه-worker>` بگذارید و حالت
  دریافت پیام را روی **Polling** قرار دهید.
- حریم خصوصی: پیام‌ها فقط از Worker خود شما عبور می‌کنند و **هیچ داده‌ای برای سازندهٔ افزونه ارسال
  نمی‌شود**. این اسکریپت محتوای پیام‌ها و توکن را ذخیره یا لاگ نمی‌کند.
- محدودیت پلن رایگان: ۱۰۰ هزار درخواست در روز.

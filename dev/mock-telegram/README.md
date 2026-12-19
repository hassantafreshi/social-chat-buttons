# Mock Telegram Bot API

A dependency-free Node server (`node:http`, Node 18+) that imitates the part of the Telegram Bot API
used by the `wpscb-telegram` add-on, so the whole live-chat flow can be tested end to end without a
real bot, without internet access and without public HTTPS. **Local testing only**: the control
endpoints have no authentication.

```sh
node dev/mock-telegram/server.mjs              # http://localhost:8081
PORT=9000 node dev/mock-telegram/server.mjs    # another port
```

## Point the add-on at it

1. Start the dev stack (`dev/README.md`); the WordPress container reaches the host as
   `host.docker.internal`.
2. In **Social Chat Buttons → Add-ons → Telegram → Advanced** set the API base to
   `http://host.docker.internal:8081`.
3. Paste any token of the form `<digits>:<35 letters, digits, _ or ->`, e.g.
   `123456:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghi`. Anything else gets `401 Unauthorized`.
4. Pick **Group** and link it by sending the `/link CODE` command through the control endpoint
   below with a negative `chat_id` (a forum supergroup), e.g. `-100123`. A positive `chat_id` is a
   private chat.

## Bot API methods (`/bot<token>/<method>`, GET or POST, JSON or form-encoded)

`getMe`, `setWebhook`, `deleteWebhook`, `getWebhookInfo`, `getUpdates`, `sendMessage`,
`editMessageText`, `editMessageReplyMarkup`, `createForumTopic`, `editForumTopic`,
`closeForumTopic`, `reopenForumTopic`, `answerCallbackQuery`, `getChat`.

Responses use the real shapes: `{ "ok": true, "result": … }` or
`{ "ok": false, "error_code": 400, "description": "Bad Request: …" }`.

- Message ids increase by one for every message (bot or agent).
- `createForumTopic` returns `{ message_thread_id, name, icon_color }` (thread ids start at 1001)
  and stores a "topic created" service message with the same id, like Telegram. Sending to an
  unknown or closed topic fails like Telegram does.
- `getUpdates` honours `offset` (earlier updates are confirmed and forgotten), `limit`,
  `allowed_updates` and `timeout` (long poll up to the timeout, max 50 s). It returns `409 Conflict`
  while a webhook is set.
- **Webhook mode**: after `setWebhook { url, secret_token }`, new updates are POSTed to `url` with
  the header `X-Telegram-Bot-Api-Secret-Token` instead of being queued. Delivery errors show up in
  `getWebhookInfo.last_error_message`.

## Control endpoints (for tests)

| Method | Path | Body | Effect |
|---|---|---|---|
| POST | `/_control/agent-message` | `{ chat_id, thread_id?, reply_to_message_id?, text, from? }` | An agent writes in the chat (in a topic when `thread_id` is set). Commands such as `/link CODE` or `/close` get a `bot_command` entity. |
| POST | `/_control/callback` | `{ data, message_id, chat_id, thread_id?, from? }` | An agent presses an inline button (`callback_query`). |
| GET | `/_control/log` | – | Every Bot API call the add-on made (method, params, response) and every webhook delivery. |
| GET | `/_control/state` | – | Webhook, queued updates, topics. |
| POST | `/_control/reset` | – | Forget everything. |

`from` defaults to `{ id: 424242, first_name: "Agent", username: "mock_agent" }`. Give an agent the
Telegram username `mock_agent` in **Agents & Schedules** so replies are attributed to them.

```sh
B=http://localhost:8081/bot123456:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghi
curl -s $B/getMe
curl -s -X POST -H 'Content-Type: application/json' \
  -d '{"chat_id":-100123,"thread_id":1001,"text":"Hello from the team"}' \
  http://localhost:8081/_control/agent-message
curl -s "$B/getUpdates?offset=0&timeout=5"
curl -s http://localhost:8081/_control/log
```

On Git Bash for Windows, set `MSYS_NO_PATHCONV=1` for curl calls whose arguments contain a command
such as `/link`, otherwise Git Bash rewrites it into a Windows path.

In webhook mode the add-on registers `http://localhost:8088/wp-json/wpscb/v1/telegram/webhook`;
the mock runs on the host, where that URL reaches the container through the published port.

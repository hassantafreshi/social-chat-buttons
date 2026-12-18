=== Social Chat Buttons – Telegram ===
Contributors: whitestudio, hassantafreshi
Tags: telegram, live chat, chat, support, customer service
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: social-chat-buttons
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Answer the live chats of Social Chat Buttons from Telegram: a support group with one topic per visitor, or a private chat with your bot.

== Description ==

This add-on connects the free live chat of **Social Chat Buttons** (version 2.0.0 or later) to Telegram.

* **Group (team) mode** – every website conversation becomes a topic in your Telegram support group. Agents simply write in the topic; the visitor sees the reply on your site.
* **Direct (solo) mode** – you answer alone in a private chat with your bot by replying to the visitor's messages.
* **Claim** and **Close** buttons, `/close` inside a topic, and @mentions of the agents on duty (from the core plugin's Agents & Schedules).
* **Webhook** (instant, needs public HTTPS) or **polling** (WP-Cron, works on local and firewalled hosts).
* Configurable **API base URL**, so a relay you deploy yourself can be used where `api.telegram.org` is blocked.

The bot token is stored encrypted and is never shown again in the admin.

Set it up under **Social Chat → Add-ons → Telegram** after activating this plugin and turning on the Telegram add-on.

= Requirements =

* Social Chat Buttons 2.0.0 or later, with the Live Chat add-on turned on.
* A Telegram bot created with @BotFather.

= Optional relay =

If your host cannot reach Telegram, deploy the small Cloudflare Worker described in `cloudflare/telegram-relay/README.md` of the Social Chat Buttons repository (https://github.com/hassantafreshi/social-chat-buttons/tree/main/cloudflare/telegram-relay) to your own free Cloudflare account, choose polling mode, and paste the Worker URL as the API base under Telegram → Advanced.

== Installation ==

1. Install and activate **Social Chat Buttons** 2.0.0 or later.
2. Upload this add-on in **Plugins → Add New → Upload Plugin** (or install it with one click through the Add-on Manager) and activate it.
3. Go to **Social Chat → Add-ons**, turn on **Live Chat** and **Telegram**, then open the **Telegram** tab and follow the wizard.

== Frequently Asked Questions ==

= I used Telegram with Social Chat Buttons 2.0.0. Do I need to set it up again? =
No. The add-on uses the same settings, so your bot, linked chat and conversations keep working after you activate it.

= What happens when I deactivate the add-on? =
Telegram stops receiving new chats, but the connection settings are kept. Delete the add-on to disconnect the bot and remove its settings.

== External services ==

This add-on sends data to an external service only after an administrator connects a bot.

* **Telegram Bot API**
  - What: messages visitors send in the live chat, the visitor name and email they entered, the page URL and browser language are sent to Telegram so your team can read and answer them; your team's replies, button presses and `/link` and `/close` commands are fetched back. The bot token is sent with every request.
  - When: only after an administrator activates this add-on, turns on the Telegram add-on and enters a bot token. Requests go to `https://api.telegram.org` (or to the API base URL the administrator sets). In webhook mode Telegram calls `/wp-json/wpscb/v1/telegram/webhook` on your site; in polling mode your site asks Telegram for updates every minute and while visitors are chatting. When the add-on is deleted it asks Telegram to remove the webhook.
  - Telegram Privacy Policy: https://telegram.org/privacy — Terms of Service: https://telegram.org/tos — Bot Developer Terms: https://telegram.org/tos/bot-developers

* **Optional relay (Cloudflare Workers)**
  - Only if the administrator deploys the relay from `cloudflare/telegram-relay` on their own Cloudflare account and enters its URL as the API base. The same data then passes through that Worker on its way to Telegram.
  - Cloudflare Privacy Policy: https://www.cloudflare.com/privacypolicy/ — Terms: https://www.cloudflare.com/website-terms/

== Changelog ==

= 1.0.3 =
* Fix: while the setup screen waits for /link in polling mode, it now fetches updates with a longer timeout (for relays and slow TLS) under its own short lock, so it no longer blocks WP-Cron polling, and a failed attempt no longer pauses replies during visitor chats.
* Accessibility: busy buttons stay focusable (aria-disabled and aria-busy) instead of dropping keyboard focus.
* Accessibility: when the setup wizard moves to another step, focus moves to the new step's heading and "Step N of 4" is announced to screen readers.
* Accessibility: copying the /link command is now announced ("Copied to the clipboard.").

= 1.0.2 =
* Fix: in polling mode, linking a chat with /link waited for WP-Cron (a minute or more, or forever when WP-Cron is disabled). The setup screen now fetches updates itself while it waits.

= 1.0.1 =
* Local and development sites may use an http:// Bot API base (for a test/mock server). Production sites still require https://.

= 1.0.0 =
* Initial release, moved out of the core plugin.

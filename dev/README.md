# Local development stack

Docker Compose stack for testing the plugin: WordPress (`wordpress:php8.2-apache`), MariaDB 11
(`mariadb:11`) and WP-CLI (`wordpress:cli-php8.2`). The repository root is mounted as
`wp-content/plugins/social-chat-buttons`, so edits are live without copying files.

All commands below are run from the repository root. Credentials are for local use only.

## Start

```sh
docker compose -f dev/docker-compose.yml up -d
```

Open <http://localhost:8088>. On the very first start the WordPress container copies core files into
its volume; wait until `docker compose -f dev/docker-compose.yml logs wordpress` shows
`apache2 -D FOREGROUND` before running WP-CLI.

## Install WordPress and activate the plugin

```sh
alias wp='docker compose -f dev/docker-compose.yml run --rm wpcli wp'

wp core install --url=http://localhost:8088 --title="SCB Dev" \
  --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email
wp rewrite structure '/%postname%/' --hard   # pretty permalinks for /wp-json/ routes
wp plugin activate social-chat-buttons
```

PowerShell has no `alias` with arguments; use the full command instead:
`docker compose -f dev/docker-compose.yml run --rm wpcli wp plugin list`.

Log in at <http://localhost:8088/wp-admin/> (admin / admin). Debug output goes to
`wp-content/debug.log` inside the `wp_data` volume:

```sh
docker compose -f dev/docker-compose.yml exec wordpress tail -f wp-content/debug.log
```

Useful commands:

```sh
wp option get wpscb_chat_settings --format=json
wp db query "SHOW TABLES LIKE '%wpscb%'"
wp cron event list
wp cron event run --due-now          # run due WP-Cron jobs (e.g. Telegram polling) right now
```

## Add-ons locally (registry → Add-on Manager → Telegram)

Telegram is not part of core any more: it is the `wpscb-telegram` add-on, distributed from the
Cloudflare add-on registry (see `docs/addons-distribution.md`). The compose file already prepares
WordPress for a local registry:

- `extra_hosts: host.docker.internal:host-gateway`, so the container can reach services on your
  machine (the registry on port 8787 and the mock Telegram API on port 8081);
- `WPSCB_ADDONS_URL` = `http://host.docker.internal:8787/v1/` in `wp-config.php`;
- `WPSCB_AM_PUBLIC_KEY` from the environment variable of the same name (empty = the key baked into
  the Add-on Manager). Changes to `docker-compose.yml` apply after
  `docker compose -f dev/docker-compose.yml up -d` recreates the WordPress container.

Full flow, from the repository root:

```sh
# 1. Start the stack (see "Start" above) with your local signing public key.
#    The first build creates .keys/addons-signing.key (git-ignored) if no key exists yet.
php bin/build-addons.php --print-public-key
export WPSCB_AM_PUBLIC_KEY="<the printed base64 key>"   # PowerShell: $env:WPSCB_AM_PUBLIC_KEY = "..."
docker compose -f dev/docker-compose.yml up -d

# 2. Install the registry Worker's dev dependency (wrangler).
npm --prefix cloudflare/addons-registry install

# 3. Build and sign the add-on zips + dist/addons/manifest.json.
php bin/build-addons.php

# 4. Upload them to the local R2 simulator.
node bin/publish-addons.mjs --local

# 5. Serve the registry on http://localhost:8787/v1/ (keep it running).
npm --prefix cloudflare/addons-registry run dev
#    (= npx wrangler dev --local --port 8787 inside cloudflare/addons-registry;
#     on a Linux Docker engine add `-- --ip 0.0.0.0` so the container can reach it)
curl -s http://localhost:8787/v1/manifest.json
```

6. Open **Social Chat Buttons → Add-ons** (<http://localhost:8088/wp-admin/admin.php?page=wpscb_addons>).
   Without the manager the Telegram card shows **Download (.zip)** (served by the local registry)
   and a link to the **Add-on Manager (.zip)**. Core itself makes no request to the registry.
7. Upload `wpscb-addon-manager-<version>.zip` (from the link or `dist/addons/wpscb-addon-manager/`) in
   **Plugins → Add New → Upload Plugin** and activate it.
8. Back on **Add-ons**, the Telegram card now shows **Install**: one click downloads the zip from the
   registry, verifies the SHA-256 and Ed25519 signature, installs and activates it. Reload the page
   and the **Telegram** tab appears; turn the Telegram switch on.
9. To test updates, bump the add-on's version, run steps 3–4 again and use **Update to x.y.z** on
   the card (or Dashboard → Updates).

Without Docker networking you can test the manual path only: download the zip and upload it.

## Telegram locally

### Without a real bot: mock Bot API

```sh
node dev/mock-telegram/server.mjs     # http://localhost:8081, see dev/mock-telegram/README.md
```

In **Add-ons → Telegram → Advanced** set the API base to `http://host.docker.internal:8081`, paste a
fake token such as `123456:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghi`, choose a mode and play the support
team with `POST http://localhost:8081/_control/agent-message` (`/link CODE`, replies in topics) and
`POST /_control/callback` (Claim / Close buttons). `GET /_control/log` shows every call the add-on
made. Both webhook and polling mode work against the mock.

### With a real bot: use polling mode

Telegram webhooks need a **public HTTPS URL**, which `http://localhost:8088` is not. In the plugin's
Telegram settings choose **Polling** as the update mode: the site calls `getUpdates` from WP-Cron
every minute (and while a visitor chat is open). Apache inside the container also listens on port
8088, so WP-Cron's loopback request to `http://localhost:8088/wp-cron.php` works. To process updates
immediately, run `wp cron event run --due-now`.

If your machine cannot reach `api.telegram.org`, deploy the relay in `cloudflare/telegram-relay/` and
put its URL in Telegram -> Advanced -> API base.

## Tests and checks (no Docker needed)

```sh
php tests/run.php
find . -name '*.php' -not -path './vendor/*' -print0 | xargs -0 -n1 php -l
```

## Stop / reset

```sh
docker compose -f dev/docker-compose.yml down        # stop, keep data
docker compose -f dev/docker-compose.yml down -v     # stop and delete the database + WordPress volumes
```

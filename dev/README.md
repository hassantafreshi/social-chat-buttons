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

## Telegram locally: use polling mode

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

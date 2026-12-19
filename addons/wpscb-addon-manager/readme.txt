=== Social Chat Buttons – Add-on Manager ===
Contributors: whitestudio, hassantafreshi
Tags: add-ons, installer, updates, live chat, social chat buttons
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

One-click install and updates for Social Chat Buttons add-ons, with every package verified by SHA-256 and an Ed25519 signature.

== Description ==

Social Chat Buttons (on WordPress.org) never downloads or installs code by itself. Its optional add-ons, such as **Telegram**, are distributed from the whitestudio add-on registry instead. Without this plugin you download each add-on as a .zip file and upload it in **Plugins → Add New → Upload Plugin**.

With the Add-on Manager active:

* The **Download** buttons on **Social Chat → Add-ons** become one-click **Install** and **Update** buttons.
* Add-on updates appear on the **Plugins** and **Dashboard → Updates** screens like any other plugin update, including automatic updates if you turn them on.
* A new **Add-on Manager** tab shows the registry address, when it was last checked, any error, and every available add-on.
* **Check for add-on updates** in this plugin's row on the Plugins screen checks the registry right away.

= Security =

* Before anything is installed, the package's SHA-256 checksum and its Ed25519 signature are checked against the public key built into this plugin. A package that fails either check is deleted and never installed.
* The manager only answers updates for plugins whose `Update URI` header is `https://addons.whitestudio.team/v1/`, so it can never replace an unrelated plugin.
* It never installs an older version over a newer one, and it remembers the newest version of each add-on it has seen in the registry: an older release offered later (for example a known-vulnerable one) is ignored and never installed, also when the add-on is not installed yet.
* Installing needs the `install_plugins` capability, updating needs `update_plugins` (administrators).
* One-click install works only where WordPress can write its own files. On servers that ask for FTP or SSH credentials, download the .zip and upload it manually.

= Requirements =

* Social Chat Buttons 2.0.0 or later. Without it, this plugin only shows a notice and does nothing else.

= For developers =

* `WPSCB_ADDONS_URL` (wp-config.php) points the manager to another registry, e.g. `http://host.docker.internal:8787/v1/` for a local Cloudflare Worker.
* `WPSCB_AM_PUBLIC_KEY` (wp-config.php) replaces the built-in public key. This is for development only (packages signed with your own test key). Never set it on a production site.
* Filter `wpscb_addons_url` changes the registry address.

== External services ==

This plugin connects to the **whitestudio add-on registry**, a Cloudflare Worker at `https://addons.whitestudio.team/v1/` (Cloudflare R2 storage), to list the available add-ons and to download them.

* **What is sent:** a plain HTTPS GET request. The request uses the user agent `WPSCB-Addon-Manager/<manager version>; WordPress/<version>` instead of WordPress' default user agent, so your site address is **not** sent. As with any web request, the server sees your server's IP address. No cookies, personal data, or site content are sent, and the registry does not log IP addresses.
* **When:** when WordPress checks for plugin updates (normally twice a day, the list is cached for 6 hours), when you open the Add-on Manager tab, when you click **Check now** or **Check for add-on updates**, and when you install or update an add-on.
* **Provider:** whitestudio, using Cloudflare. Privacy policy: https://whitestudio.team/privacy/ – Cloudflare's privacy policy: https://www.cloudflare.com/privacypolicy/

== Installation ==

1. Install and activate **Social Chat Buttons** 2.0.0 or later.
2. Upload this plugin's .zip in **Plugins → Add New → Upload Plugin** and activate it.
3. Go to **Social Chat → Add-ons** and click **Install** on the add-on you want.

== Frequently Asked Questions ==

= Why is this not on WordPress.org? =

WordPress.org plugins may not install or update code from other servers. Social Chat Buttons follows that rule, so the one-click installer is a separate plugin.

= The Install button says WordPress cannot write files =

Your server asks for FTP or SSH credentials to change plugins. Download the add-on's .zip file from the Add-ons screen and upload it in Plugins → Add New → Upload Plugin.

= What happens when I uninstall the Add-on Manager? =

Its cached registry data is removed. Add-ons you installed stay installed and keep working; you can update them manually.

== Changelog ==

= 1.0.2 =
* Security: the manager remembers the highest version of each add-on it has accepted from the registry and refuses any older release, for fresh installs as well as updates, so an old signed package cannot be pushed again.
* Accessibility: the "Check now", "Install" and "Update" buttons keep keyboard focus while busy and after the action; results are announced once through the status region.

= 1.0.1 =
* Fix: the Add-on Manager tab showed only its title (status and add-on list were not rendered).

= 1.0.0 =
* First release: one-click install and updates from the add-on registry, SHA-256 and Ed25519 verification, Add-on Manager tab, "Check for add-on updates" row action.

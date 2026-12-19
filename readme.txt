=== User Access Hub ===
Contributors: sjoudry
Tags: sso, single sign-on, login, user management, roles
Requires at least: 5.0
Tested up to: 7.2
Requires PHP: 7.3
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Give people access to all your WordPress and Drupal sites from one place. They log in with User Access Hub; you add and remove them once.

== Description ==

User Access Hub manages who can log in to your sites. You give someone access to a site, with the roles they should have, in the hub. They log in with **Log in with User Access Hub** on the site's login page. When you remove their access, the site blocks the account.

* **One place for people and roles** across WordPress and Drupal sites.
* **Logins through the hub.** Accounts linked to the hub can't log in with a password, application passwords or XML-RPC.
* **Removals reach the site** straight away, with retries for a week if it can't be reached. Login sessions last 12 hours by default, so a removed person can't stay logged in for long.
* **Only the roles you choose.** The hub can give only the roles ticked on the site, and only the site can change that list. Administrator is never ticked unless you tick it.
* **Updates for every site in one list:** WordPress, plugin and theme versions, compared with wordpress.org by the hub.
* **Nothing secret is stored on the site.** The site checks the hub's signatures with its published public keys.
* **Break-glass:** `wp uah login-link <user>` gives a one-time login link for when the hub can't be used.

= Pricing =

User Access Hub is a paid service. **Includes 24 free credits: two sites free for a year. Then from $5 per site per month.** Staging and local copies of a site are free. The plugin is free and keeps working; the service enforces its own limits.

= Getting started =

1. Install and activate the plugin.
2. Go to **Settings › User Access Hub** and choose **Connect to User Access Hub**. You'll sign up or log in, and approve the site.
3. In the hub, give people access to the site, with their roles.

Start with [Connect your first site](https://docs.useraccesshub.com/getting-started/connect/); all the guides are at [docs.useraccesshub.com](https://docs.useraccesshub.com/).

== External services ==

This plugin connects your site to User Access Hub, a service run by the plugin's author. It doesn't work without it. Nothing is sent until an administrator chooses **Connect to User Access Hub**.

**When you connect**, your browser goes to www.useraccesshub.com with the site's address, its name (from Settings › General) and a one-time code. The site then sends api.useraccesshub.com the code, the WordPress version, the plugin's version and the managed roles (their names and labels, and which is Administrator).

**When someone logs in**, their browser goes to www.useraccesshub.com with the site's ID and address, and the page they were on; the hub posts a signed login back with their hub user ID, name, email address and roles.

**The site fetches the hub's public keys** from keys.useraccesshub.com when it needs them to check a signature (kept for five minutes), and once an hour for its checks. Nothing about the site is sent.

**The hub sends the site signed requests**, from api.useraccesshub.com to `/?rest_route=/useraccesshub/v1/...` on your site: to check the address, to read the managed roles, to remove people's access or change their roles, and, once a day for the site's main address, to ask for its package report. **The package report** is the WordPress version and the name, version and update source (wordpress.org or not) of each active plugin and the active theme. Nothing else about the site, its content or its other users is sent.

* Terms of service: https://www.useraccesshub.com/legal/terms
* Privacy policy: https://www.useraccesshub.com/legal/privacy

== Installation ==

1. Install the plugin from Plugins › Add New, or upload it to `wp-content/plugins/useraccesshub`.
2. Activate it.
3. Go to Settings › User Access Hub and connect.

WordPress must be at the root of its address (for example `https://example.com/`, not `https://example.com/blog/`). The server needs PHP's OpenSSL extension.

If a security plugin or firewall blocks the REST API, allow `/?rest_route=/useraccesshub/v1/` so the hub can reach the site.

== Frequently Asked Questions ==

= What happens to existing accounts? =

When someone logs in through the hub for the first time, an account with the same email address is linked to them, administrators too. Its password is replaced with a random one, its application passwords are deleted and its sessions end; its content and its roles the hub doesn't manage stay. Without such an account, one is created.

= Can people still log in with a password? =

Accounts that aren't linked to the hub log in as before. Linked accounts log in only through the hub.

= What if the hub is down? =

Run `wp uah login-link <user>` on the server. The link works once, within 15 minutes, and the session lasts at most an hour.

= How do I stop using it? =

Deactivate the plugin. It asks what happens to the accounts linked to the hub: keep them as normal accounts, remove their roles, or delete them. Deleting the plugin then removes its settings, its log and the links on accounts.

== Changelog ==

= 2.0.0 =
* A new version for the new User Access Hub: Connect button, logins through the hub, managed roles, removals, break-glass and the package report. Version 1's settings are removed, and the site is connected again with the Connect button.

= 1.0.3 =
* Version 1.

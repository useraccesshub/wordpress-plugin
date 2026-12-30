# Changelog

## 2.0.0, unreleased

Version 2 connects to User Access Hub with a Connect button and holds no keys
or secrets. Version 1's settings are removed on upgrade, so the site starts
at "Not connected".

- Removed version 1's on/off switch, API key, public key, handshake, default
  role and "allow local login" settings, and its `/spoke/api/*` endpoints.
- Settings › User Access Hub: Connection (Connect to User Access Hub, waiting
  for approval, connected with the checks, and Connect this environment for
  a copy at a new address), Managed roles (every role but administrator
  ticked on install; administrator is admin-level and asks to confirm) and
  Login (session length, where to go after logging in).
- Checks every hour on WP-Cron and with Run checks now: the hub's keys, the
  server clock, HTTPS, messages from the hub, and a WordPress in a folder
  (which the hub can't reach). Failures show on the Dashboard.
- A Connect notice on the Dashboard and Plugins page until the site is
  connected, and a Settings link on the Plugins page.
- Log in with User Access Hub above the login form: a state and nonce, a
  SameSite=None state cookie, and the hub's signed token posted back to
  /?rest_route=/useraccesshub/v1/sso. Accounts are linked by the hub user ID
  (uah_sub); an account with the same email converts (new random password,
  application passwords deleted, sessions ended), otherwise one is created.
  The hub sets the managed roles; other roles stay. Refusals return to the
  login page with the reason.
- Accounts linked to User Access Hub get in only through the hub: every
  request checks that the session was made by the hub (within the Login
  tab's session length) or by break-glass (an hour); other sessions are
  ended and sent to the login page with the reason. Passwords (the login
  form, XML-RPC), password resets and application passwords are refused
  for linked accounts, and so is any login without a session.
- `wp uah login-link <user>`: a one-time login link for when the hub can't
  be used. It works once within 15 minutes (only its hash is kept), asks
  for a click before logging in, and starts a session of at most an hour,
  recorded in the log.
- The hub's signed requests at /?rest_route=/useraccesshub/v1/verify,
  roles, notifications and packages. Notifications carry each person's
  whole state with a version; a removal takes away the managed roles,
  blocks the account and ends its sessions. The package report is
  WordPress's version, the active plugins and the active theme; plugins and
  themes whose Update URI isn't wordpress.org are marked custom. Other
  plugins' REST authentication errors don't apply to these endpoints.
- When logins are stopped in the hub (the emergency stop), the hub's signed
  request to /?rest_route=/useraccesshub/v1/logout logs out everyone who
  logged in through it. Local accounts and one-time links aren't affected.
- Users: a User Access Hub column (Linked, Blocked, —) and "Hub: linked"
  and "Hub: blocked" views. A linked account's profile says it logs in
  through the hub, keeps its email (it comes from the hub), has no
  password fields, and shows the hub account, when it was linked, the
  last login and which roles the hub manages.
- Settings › User Access Hub › Log: logins, refusals, linked and blocked
  accounts, break-glass and settings changes from the last 90 days, 25 a
  page, filtered by event and account or email. Tokens are never logged.
- Disconnect asks what happens to the linked accounts: keep them as
  normal accounts (the default), remove their roles, or delete them and
  give their content to another account. The plugin's Deactivate link asks
  the same question ("Disconnect and deactivate"); deactivating from the
  command line or in bulk keeps the accounts and logs it.
  `wp uah disconnect --accounts=keep|remove-roles|delete [--reassign=<user>]`
  chooses first. Deleting the plugin removes its settings, log and the
  links on accounts.
- readme.txt rewritten for 2.0.0: what it does, the pricing, getting
  started, and the external services it uses with what each is sent.
- Requires WordPress 5.0 and PHP 7.3.
- Development: PHPStan level 6, WPCS with PHP 7.3 compatibility, PHPUnit
  with WordPress's test suite, and GitHub Actions CI with gitleaks.

## 1.x

- Fixed the SSO redirect to the hub, which sent an empty site ID.
- Removed an implicitly nullable parameter that PHP 8.4 deprecates.
- Upgraded development tools: WordPress Coding Standards 3.4.1 (security advisory), PHPStan 2; PHPStan now runs without a WordPress install.

## User Access Hub 1.0.3, 2024-05-02

- Added the ability to override configuration values.
- Added development tools - phpcs and phpstan - and fixed issues they report.

## User Access Hub 1.0.2, 2024-04-07

- Added /spoke/api/packages endpoint to allow the hub to pull core/module/theme data.
- Fixed issue with rewrites being lost when switching themes.
- Added some functionality (phpcs, etc).

## User Access Hub 1.0.1, 2024-04-03

- Removed type hint on class-plugin.php so it works in PHP 7.0.

## User Access Hub 1.0.0, 2024-03-31

- Initial port of the Drupal module (https://www.drupal.org/project/useraccesshub)

# Changelog

## 2.0.0, unreleased

Version 2 connects to User Access Hub with a Connect button and holds no keys
or secrets. Version 1's settings are removed on upgrade, so the site starts
at "Not connected".

- Removed version 1's on/off switch, API key, public key, handshake, default
  role and "allow local login" settings, and its `/spoke/api/*` endpoints.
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

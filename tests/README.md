# Tests

PHPUnit tests that run inside WordPress's own test suite
(`wp-phpunit/wp-phpunit`), with the plugin loaded as a must-use plugin. The
suite empties a database of its own, `wordpress_test`, before each run.

## In a DDEV test site

The local test sites (useraccesshub/operations, `local-sites/`) mount this
checkout at `wp-content/plugins/useraccesshub`. From the newest one:

```sh
cd ~/sites/useraccesshub.com/local-sites/uah-wp72
ddev exec -d /var/www/html/wp-content/plugins/useraccesshub composer install
ddev exec -d /var/www/html/wp-content/plugins/useraccesshub vendor/bin/phpunit
ddev exec -d /var/www/html/wp-content/plugins/useraccesshub vendor/bin/phpcs
ddev exec -d /var/www/html/wp-content/plugins/useraccesshub vendor/bin/phpstan analyse --memory-limit=1G
```

`tests/wp-tests-config.php` defaults to the site's own WordPress at
`/var/www/html` and DDEV's database as `root`, which can create
`wordpress_test`. Set `WP_CORE_DIR` and the `WP_TESTS_DB_*` variables to run
elsewhere.

## The oldest WordPress

WordPress 5.0's test suite runs on PHPUnit 6 and PHP 7.3, so the installed
tools (PHP 8.4, PHPUnit 9) can't run there. CI's lowest job installs its own
set; to do the same in `uah-wp50`, copy the plugin and swap the tools there:

```sh
cd ~/sites/useraccesshub.com/local-sites/uah-wp50
ddev exec bash -c 'rm -rf /tmp/uah && mkdir /tmp/uah \
  && tar -C /var/www/html/wp-content/plugins/useraccesshub --exclude=./vendor --exclude=./.git -cf - . | tar -xf - -C /tmp/uah \
  && cd /tmp/uah \
  && composer remove -q --dev --no-update php-stubs/wp-cli-stubs phpcompatibility/phpcompatibility-wp phpstan/extension-installer phpstan/phpstan squizlabs/php_codesniffer szepeviktor/phpstan-wordpress wp-coding-standards/wpcs \
  && composer config audit.block-insecure false \
  && rm composer.lock \
  && composer require -q --dev -W "wp-phpunit/wp-phpunit:5.0.*" "phpunit/phpunit:^6.5" "yoast/phpunit-polyfills:^1.1" \
  && vendor/bin/phpunit'
```

Tests are therefore written for PHPUnit 6.5 to 9: `set_up()` and
`tear_down()` instead of `setUp()` and `tearDown()`, and the assertions the
PHPUnit Polyfills provide. WordPress 5.9 added both to its test case; for
older WordPress, `includes/class-testcase-base-legacy.php` adds them, and the
bootstrap picks the base class that fits.

## The fake hub

The tests never contact User Access Hub. `includes/class-fake-hub.php` makes
an RSA key for each test, signs what the hub signs (SSO tokens and hub-to-site
requests), and answers the plugin's requests to `https://api.hub.test`
through `pre_http_request`: the key set at `/v1/hub/keys` (with an ETag), and
whatever a test adds to its `routes`. Every request is recorded. A token from
another `Fake_Hub` stands in for a forgery. `TestCase` fixes the clock
(`UserAccessHub\Clock`) at the start of each test.

## Static analysis

- **WPCS** (`phpcs.xml.dist`): WordPress-Extra and WordPress-Docs, plus
  PHPCompatibilityWP for PHP 7.3 and later. The plugin's minimum PHP is 7.3,
  for WordPress 5.0 to 5.2, so no typed properties, arrow functions, `match`
  or other later syntax.
- **PHPStan** (`phpstan.neon`) at level 6, with `phpVersion` 7.3 and the
  WordPress extension. It runs without a WordPress install:
  `tests/phpstan-bootstrap.php` defines the constants the plugin uses.

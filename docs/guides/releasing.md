---
title: Releasing and distribution
description: How PV Multisite Offsite Backups ships via Composer (semver tags and built branches) and WordPress.org SVN.
---

## Distribution channels

The plugin supports two clean distribution workflows with zero runtime Composer dependencies:

1. **Composer (GitHub VCS / Packagist)**
   - **Tagged releases (`^0.2.0`)**: `.gitattributes` marks every development-only file and directory (`tests/`, `docs/`, `bin/`, `.github/`, `phpstan.dist.neon`, `rector.php`, etc.) as `export-ignore`, so Composer dist archives for semver tags (`v0.2.0`, `v1.0.0`) contain only runtime files plus `composer.json`.
   - **Built branches (`dev-main-built` / `dev-release-built`)**: `.github/workflows/ci.yml` publishes `<branch>-built` on every passing push using `.deploy.gitignore`, and `.github/workflows/release.yml` updates `release-built` on stable tagged releases.
2. **WordPress.org Plugin Directory + GitHub Release ZIP**
   - `pv-ms-offsite-backups.php` omits `Update URI` so WordPress.org updates work cleanly.
   - `readme.txt` provides the WordPress.org directory listing, and `.distignore` controls both `bin/build-dist.php` (`composer dist`) and `10up/action-wordpress-plugin-deploy@stable`.
   - `.github/workflows/ci.yml` and `.github/workflows/release.yml` both run `WordPress/plugin-check-action@v1` against the staged distribution directory.

## Cutting a release

1. Update the version number in **both** places (CI and PHPUnit fail if they drift):
   - `Version:` in `pv-ms-offsite-backups.php`
   - `Stable tag:` and `== Changelog ==` in `readme.txt`
2. Move entries from `## [Unreleased]` to the new version heading in `CHANGELOG.md`.
3. Run local verification:
   ```sh
   composer check
   composer test:start && composer test && composer test:stop
   composer dist
   ```
4. Commit the version bump on `main`, push `main`, then create and push a matching semver tag:
   ```sh
   git tag v0.2.0
   git push origin main v0.2.0
   ```
5. `.github/workflows/release.yml` automatically:
   - Verifies the tag matches `pv-ms-offsite-backups.php` and `readme.txt`
   - Runs `composer check`, PHP 7.4 entry-file linting, Multisite PHPUnit, and WordPress.org Plugin Check
   - Builds `dist/pv-ms-offsite-backups.zip` and publishes a GitHub Release with the installable ZIP attached
   - Updates `release-built` for Composer tracking
   - Deploys to WordPress.org SVN via `10up/action-wordpress-plugin-deploy@stable` (skipped with a notice until `SVN_USERNAME` and `SVN_PASSWORD` repository secrets are added; pre-release tags such as `v0.2.0-rc.1` always run with `dry-run: true`)

## Updating WordPress.org banners, icons, screenshots, and Live Preview blueprint

Place WordPress.org directory assets (`banner-1544x500.png`, `icon-256x256.png`, `screenshot-1.png`, etc.) and the WordPress Playground Live Preview blueprint (`blueprints/blueprint.json`) in `.wordpress-org/` on `main`. `.github/workflows/wporg-assets.yml` automatically syncs `.wordpress-org/` to SVN `/assets/` without cutting a code release once `SVN_USERNAME` and `SVN_PASSWORD` are configured.

### Pre-submission checks (Plugin Check & WordPress Playground)

Before submitting a release ZIP (`dist/pv-ms-offsite-backups.zip`) to WordPress.org:

1. **Plugin Check (PCP)**: CI runs `WordPress/plugin-check-action@v1` on `dist/pv-ms-offsite-backups/`. To run the same scan locally inside `wp-env`:
   ```sh
   composer dist
   composer test:start
   npx --yes @wordpress/env@12 run --config=.wp-env.test.json cli wp plugin install plugin-check --activate
   npx --yes @wordpress/env@12 run --config=.wp-env.test.json cli bash -lc 'rm -rf /tmp/pcp && mkdir -p /tmp/pcp && cp -R /var/www/html/wp-content/plugins/pv-ms-offsite-backups/dist/pv-ms-offsite-backups /tmp/pcp/pv-ms-offsite-backups && wp plugin check /tmp/pcp/pv-ms-offsite-backups --slug=pv-ms-offsite-backups --mode=new --categories=plugin_repo,security,general --require=./wp-content/plugins/plugin-check/cli.php'
   ```
2. **WordPress Playground Live Preview**: `.wordpress-org/blueprints/blueprint.json` enables Multisite, installs the plugin, network-activates it (`Network: true`), and opens Network Admin Plugins (`/wp-admin/network/plugins.php`) on PHP 8.4 + SQLite. To test a local build before publishing to WordPress.org, run `@wp-playground/cli` against `dist/pv-ms-offsite-backups/` with `--php=8.4 --site-url=http://playground.internal`. Once live on WordPress.org, enable public previews in the plugin's Advanced View.

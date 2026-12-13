---
title: Releasing and distribution
description: How PV Multisite Offsite Backups ships via Composer (semver tags and built branches) and WordPress.org SVN.
---

## Distribution channels

The plugin supports two clean distribution workflows with zero runtime Composer dependencies:

1. **Composer (GitHub VCS / Packagist)**
   - **Tagged releases (`^0.1`)**: `.gitattributes` marks every development-only file and directory (`tests/`, `docs/`, `bin/`, `.github/`, `phpstan.dist.neon`, `rector.php`, etc.) as `export-ignore`, so Composer dist archives for semver tags (`v0.1.0`, `v1.0.0`) contain only runtime files plus `composer.json`.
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
   git tag v0.1.0
   git push origin main v0.1.0
   ```
5. `.github/workflows/release.yml` automatically:
   - Verifies the tag matches `pv-ms-offsite-backups.php` and `readme.txt`
   - Runs `composer check`, PHP 7.4 entry-file linting, Multisite PHPUnit, and WordPress.org Plugin Check
   - Builds `dist/pv-ms-offsite-backups.zip` and publishes a GitHub Release with the installable ZIP attached
   - Updates `release-built` for Composer tracking
   - Deploys to WordPress.org SVN via `10up/action-wordpress-plugin-deploy@stable` (skipped with a notice until `SVN_USERNAME` and `SVN_PASSWORD` repository secrets are added; pre-release tags such as `v0.1.0-rc.1` always run with `dry-run: true`)

## Updating WordPress.org banners, icons, and screenshots

Place WordPress.org directory assets (`banner-1544x500.png`, `icon-256x256.png`, `screenshot-1.png`, etc.) in `.wordpress-org/` on `main`. `.github/workflows/wporg-assets.yml` automatically syncs `.wordpress-org/` to SVN without cutting a code release once `SVN_USERNAME` and `SVN_PASSWORD` are configured.

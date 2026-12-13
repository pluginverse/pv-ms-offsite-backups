# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [0.1.0] - 2026-12-13

### Added

- Network-wide shared backup queue table (`{$wpdb->base_prefix}pv_ms_offsite_backup_queue`) with binary-collated (`utf8mb4_bin`) S3 keys, atomic worker leases with renewal heartbeats, idempotent DB-enforced deduplication, per-key in-flight serialization, and opposite-intent superseding.
- Public hook API (`pv/ms-offsite-backups/*`) for enqueueing single or batched items, queueing site prefix deletions, querying status, requeuing failed items, processing the queue, and receiving lifecycle and alerting events.
- Zero-dependency AWS Signature Version 4 S3 client supporting single-part PUT, bounded-memory Multipart Upload, plain `DeleteObject`, `ListObjectsV2`, and batch `DeleteObjects` with Glacier Instant Retrieval (`GLACIER_IR`) and SSE-S3 (`AES256`) defaults.
- Hourly main-site network WP-Cron worker with configurable batch size, wall-clock time budget, retry cap (default 5), 500-delete safety cap per run (parking deletes while continuing `put` uploads), and systemic-failure circuit breaker.
- Built-in native WordPress media module tracking `_wp_attached_file` uploads, edits/replacements, and deletions (with shared-file safety checks) and recording confirmed timestamps in `backup_sent_at` attachment post meta.
- Site-deletion prefix pruning on `wp_delete_site` with strict `wp-content/uploads/sites/<blog_id>/` validation and fail-closed live site-existence verification (leaving archived sites intact).
- WP-CLI command suite (`wp pv-ms-offsite-backups status|list|backfill|process|failed|requeue|create-table`) with `--allow-mass-delete` override and resumable keyset-paginated backfills.
- WordPress.org Plugin Check compliance, Multisite WordPress Playground Live Preview blueprint (`.wordpress-org/blueprints/blueprint.json`), module integration guide, S3 bucket/IAM/lifecycle/restore runbook, and Composer + WordPress.org release workflows (`readme.txt`, `.distignore`, `.gitattributes`, `bin/build-dist.php`, GitHub Actions CI/Release/Assets pipelines).

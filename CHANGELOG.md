# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

### Added

- Network-wide shared backup queue table (`{$wpdb->base_prefix}pv_ms_offsite_backup_queue`) with atomic worker leases, idempotent deduplication, and opposite-intent superseding.
- Public hook API (`pv/ms-offsite-backups/*`) for enqueueing single or batched items, querying status, requeuing failed items, processing the queue, and receiving lifecycle and alerting events.
- Zero-dependency AWS Signature Version 4 S3 client supporting single-part PUT, bounded-memory Multipart Upload, plain `DeleteObject`, `ListObjectsV2`, and batch `DeleteObjects` with Glacier Instant Retrieval (`GLACIER_IR`) and SSE-S3 (`AES256`) defaults.
- Hourly main-site network WP-Cron worker with configurable batch size, wall-clock time budget, retry cap (default 5), and 500-delete safety cap per run.
- Built-in native WordPress media module tracking `_wp_attached_file` uploads, edits/replacements, and deletions with `backup_sent_at` confirmation post meta.
- Site-deletion prefix pruning on `wp_uninitialize_site` with strict `wp-content/uploads/sites/<blog_id>/` validation and live site-existence verification (leaving archived sites intact).
- WP-CLI command suite (`wp pv-ms-offsite-backups status|backfill|process|requeue|failed|create-table`) with `--allow-mass-delete` override and resumable keyset-paginated backfills.
- Module integration guide, S3 bucket/IAM/lifecycle/restore documentation, and Composer + WordPress.org release workflows (`readme.txt`, `.distignore`, `.gitattributes`, `bin/build-dist.php`, GitHub Actions CI/Release/Assets pipelines).

# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [0.2.0] - 2026-12-20

### Added

- Successful PUTs now include a nullable S3 version ID, byte count and lowercase SHA-256 in both existing `item_sent` actions. Single and multipart uploads measure the bytes sent, including retries on non-seekable streams. Deletes still omit version IDs and return null for all three receipt fields.
- The read-only `resolve_s3_key` filter uses enqueue validation, environment prefix and module/owner customization.
- The read-only `get_site_status` filter and `status --site=<blog-id> --format=json` report all module and operation groups, stale leases and oldest pending time. Invalid scopes and unavailable queues return errors. Global status is unchanged.

### Fixed

- The sender renews the lease before each S3 attempt, including retries, and during slow source reads that continue to make progress. A short lease is extended for the run to cover the filtered request timeout plus 15 seconds. Expired workers cannot renew, send more work or publish confirmations. A worker may still abort its own unfinished multipart upload.
- The sender renews the live lease before each module and global `item_sent` action. A slow upload no longer consumes the module action's time, and the global action gets a fresh lease. A PUT interrupted by lease loss between notifications stays available for retry.
- A fully confirmed delete can retire after lease expiry only if the original token still matches. It counts toward the delete cap even if one or both success notifications were skipped. This avoids repeating the delete solely because the lease expired.
- Scoped CLI status skips schema repair and cron scheduling even when the site selector comes from WP-CLI configuration.
- Uploads reject inconsistent lengths and incomplete multipart results. Multipart ETags can also come from completion XML.
- Files larger than one configured chunk use multipart upload even when the multipart threshold is higher. This bounds memory use for known-size files as well as streams of unknown length.
- Enqueue and lookup normalize leading slashes and spaces consistently and reject URLs and control characters that trimming could previously hide. The public single-item queue filter now applies custom key generation once.
- Plugin Check runs on PHP 8.4 in CI and release builds. The distribution includes the GPL license and explains what data the configured storage service receives.

### Upgrade

Composer consumers that need these APIs should change `^0.1` to `^0.2.0`. See [the upgrade instructions](readme.md#upgrading-for-put-receipts). No queue migration, new writer permissions or historical requeue is required.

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

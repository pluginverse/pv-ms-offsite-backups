=== PV Multisite Offsite Backups ===
Contributors: pluginverse, spenserhale
Tags: multisite, s3, backups, media, wp-cli
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 0.2.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Network-wide offsite media backup queue, zero-dependency S3 sender, and native WordPress media module for WordPress Multisite.

== Description ==

PV Multisite Offsite Backups is an enterprise, network-activated WordPress Multisite plugin that ships media uploads to Amazon S3 (or S3-compatible object storage) through a single shared network queue and zero-dependency Signature Version 4 sender.

Designed for Multisite networks managed as code (and equally compatible with single-site WordPress installs), it ships with no per-site settings screens and stores no S3 credentials in `wp_options`. All configuration, secrets, alerting, and downstream module integrations work through WordPress hooks under `pv/ms-offsite-backups/*`.

= Key Features =

* **Shared network-wide backup queue** (`{$wpdb->base_prefix}pv_ms_offsite_backup_queue`) with byte-exact S3 keys, atomic database deduplication, per-key in-flight serialization, atomic worker leases with renewal heartbeats, and opposite-intent superseding.
* **Zero-dependency S3 sender**: hand-signed AWS Signature Version 4 client over WordPress's native HTTP API (`wp_remote_request`), supporting single-part PUT, bounded-memory Multipart Upload (compatible with PHP stream wrappers), `ListObjectsV2`, plain `DeleteObject`, and batch `DeleteObjects`.
* **Versioned retention & pruning**: defaults to Glacier Instant Retrieval (`GLACIER_IR`) and SSE-S3 (`AES256`) with no `x-amz-acl` header. WordPress deletes issue plain S3 deletes (delete markers only, never deleting versions), working with S3 Versioning and a 90-day lifecycle rule.
* **Operational safety rails**: configurable batch size, wall-clock time budget, retry cap (default 5 attempts before stopping and firing `item_exhausted`), 500-delete safety cap per run (parks deletes and fires `delete_cap_exceeded` while `put` backups continue), systemic-failure circuit breaker, and strict prefix + fail-closed site-existence checks before prefix deletion.
* **Built-in native media module**: tracks `_wp_attached_file` originals on upload, edit/replace, and permanent delete, recording confirmed Unix timestamps in `backup_sent_at` attachment post meta.
* **Site deletion pruning**: queues one `delete_prefix` for `wp-content/uploads/sites/<blog_id>/` when a subsite is deleted (`wp_delete_site`), leaving archived sites intact.
* **WP-CLI command suite**: `wp pv-ms-offsite-backups status|list|backfill|process|failed|requeue|create-table`.
* **Hook-first extensibility**: downstream plugins and site code add custom upload directories (form uploads, recordings, custom stores) to the shared queue without coupling to S3 or plugin classes.

= External service =

Offsite backups require an Amazon S3 bucket or an S3-compatible storage service that you configure. After you supply valid bucket credentials, the plugin sends file contents and object keys (which can include filenames) to that bucket when the backup queue runs. It also sends requests to list or delete objects when processing queued deletions. Uploaded files may contain personal data.

An AWS account and bucket are required when using [Amazon S3](https://aws.amazon.com/s3/). See the [AWS Service Terms](https://aws.amazon.com/service-terms/) and [AWS Privacy Notice](https://aws.amazon.com/privacy/). If you configure another S3-compatible provider, that provider receives the requests and its terms and privacy policy apply.

== Installation ==

= From WordPress.org or ZIP =

1. Upload the `pv-ms-offsite-backups` folder to `/wp-content/plugins/` (or install from Plugins > Add New / Network Admin > Plugins > Add New).
2. Network-activate the plugin in Network Admin > Plugins on Multisite, or activate it normally in Plugins on a single-site install.
3. Supply your S3 bucket, region, and least-privilege credentials via the `pv/ms-offsite-backups/s3_credentials` filter in an mu-plugin (reading from environment variables, constants, or a secrets vault).

= Via Composer =

Install a tagged release or track the compiled `main-built` branch from GitHub using `composer/installers`. See `readme.md` for full hook and WP-CLI documentation.

== Frequently Asked Questions ==

= Does this work on single-site WordPress? =

Yes. On Multisite, the `Network: true` header enforces network-wide activation. On a single-site WordPress install, WordPress allows normal plugin activation, the queue table keeps `blog_id = 1`, cron runs on the site, and uploads are stored under `wp-content/uploads/...`.

= Where is the settings page? =

There is intentionally no settings screen. Multisite networks typically manage infrastructure settings as code, and S3 credentials should not live in `wp_options`. Configure the plugin through `pv/ms-offsite-backups/s3_credentials` and `pv/ms-offsite-backups/config` in an mu-plugin.

= What IAM permissions does WordPress need? =

Grant only `s3:PutObject`, `s3:AbortMultipartUpload`, `s3:ListBucket` (scoped to `wp-content/uploads/sites/*`), and `s3:DeleteObject`. Do not grant `s3:GetObject` or `s3:DeleteObjectVersion` to runtime credentials.

= Does deleting an attachment or site permanently destroy the backup right away? =

No. On a versioned S3 bucket, plain deletes write a delete marker and preserve object data as noncurrent versions until your S3 lifecycle rule expires them (recommended: 90 days for Glacier Instant Retrieval).

= Does archiving a site delete its backup? =

No. Archiving a site does not trigger `wp_delete_site`. Archived sites remain backed up and are included in `wp pv-ms-offsite-backups backfill --network`.

= What happens when a run sees more than 500 deletes? =

The sender parks delete operations for that run, logs a critical entry, and fires `pv/ms-offsite-backups/delete_cap_exceeded` while continuing to drain `put` backups. Inspect queued deletes with `wp pv-ms-offsite-backups list --operation=delete` and run `wp pv-ms-offsite-backups process --allow-mass-delete` for intentional cleanups.

== Changelog ==

= 0.2.0 =
* Successful PUTs report the S3 version ID when available, payload byte count and SHA-256 through the existing confirmation actions.
* New read-only filters resolve upload keys and report queue health for one site. WP-CLI supports `wp pv-ms-offsite-backups status --site=12 --format=json`.
* The sender checks upload lengths and multipart completion, and renews its lease during slow reads, before requests and before each confirmation action.
* No queue migration, new S3 permissions or historical requeue is required.

= 0.1.0 =
* Initial release: network-wide shared backup queue, zero-dependency AWS SigV4 S3 sender, native WordPress media module, subsite deletion prefix pruning, hook/filter API, and WP-CLI command suite.

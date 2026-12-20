# PV Multisite Offsite Backups

Network-wide offsite media backup queue, zero-dependency S3 sender, and native WordPress media module for WordPress Multisite.

Designed to be network-activated on Multisite (and equally compatible with single-site WordPress, where `blog_id` stays `1`) and configured entirely in code through WordPress hooks and filters—no settings pages, no credentials stored in the database, and no runtime Composer dependencies.

## Features

- **Shared network-wide queue** (`{$wpdb->base_prefix}pv_ms_offsite_backup_queue`) with binary-collated (`utf8mb4_bin`) S3 keys, atomic DB-enforced queued deduplication, per-key in-flight serialization, atomic worker leases with renewal heartbeats, and opposite-intent superseding.
- **Single S3 sender** with a built-in AWS Signature Version 4 client over WordPress's HTTP API: supports single-part PUT, bounded-memory Multipart Upload for large files (compatible with PHP stream wrappers such as VIP File System), `ListObjectsV2` (`encoding-type=url`), plain `DeleteObject`, and batch `DeleteObjects`.
- **Least-privilege versioned pruning**: WordPress deletes issue plain S3 deletes (delete markers only, never deleting object versions), relying on S3 Versioning + a 90-day lifecycle rule for retention.
- **Safety rails**: per-run batch size, wall-clock time budget, retry cap (default 5 attempts before stopping and alerting), 500-delete safety cap per run (parks deletes and alerts while `put` backups keep running; overridable via WP-CLI `--allow-mass-delete`), systemic-failure circuit breaker, and strict prefix + fail-closed live site-existence verification before any `delete_prefix` runs.
- **Built-in native media module**: tracks `_wp_attached_file` uploads, edits/replacements, and deletions (skipping S3 delete when another attachment shares the same file), recording confirmed Unix timestamps in `backup_sent_at` attachment post meta.
- **Extensible by design**: downstream plugins and site integrations (form uploads, call recordings, custom upload stores) plug into the shared queue through hooks and never talk to S3 directly.
- **WP-CLI suite**: `status`, `list`, resumable keyset-paginated `backfill`, `process`, `failed`, `requeue`, and `create-table`.

## Installation

Install a tagged release or the built branch with Composer (runtime files only, no `vendor/` or dev files):

```json
{
  "repositories": [
    { "type": "vcs", "url": "https://github.com/pluginverse/pv-ms-offsite-backups" }
  ],
  "require": {
    "pluginverse/pv-ms-offsite-backups": "^0.2.0"
  }
}
```

Or track `"dev-main-built"` / `"dev-release-built"` for branch-based Composer installs, or install the WordPress.org package / GitHub Release `.zip`.

Network-activate the plugin on Multisite, activate it normally on single-site WordPress, or load it from `client-mu-plugins/` and run `wp pv-ms-offsite-backups create-table` on deploy.

Uninstalling the plugin drops the network queue table, deletes the schema version site option, and clears the main-site cron event. Per-attachment `backup_sent_at` post meta is left in place on sites so backup history is not destroyed on accidental uninstall.

### Upgrading for PUT receipts

PUT receipts and read-only site checks are available from **0.2.0**. Consumers that require these APIs should change `^0.1` to **`^0.2.0`**. Composer's `^0.1` range stops before 0.2.0.

1. Prepare the consumer's receipt store and listener. During a rolling upgrade, treat absent filters, missing fields and old confirmations as unknown.
2. Run `composer require 'pluginverse/pv-ms-offsite-backups:^0.2.0'` in the consuming project. Review the lockfile and load the new code on every writer and worker. Restart long-running PHP processes.
3. Keep the current queue, cron, credentials and permissions. No schema migration or reactivation is needed. Check custom paths for URLs, control characters or leading spaces mixed with slashes. Keep key filters deterministic. The default lease covers the standard request timeout and backoff. For custom retry delays or blocking stream wrappers, allow enough time for a single blocking call between renewals.
4. Check `wp pv-ms-offsite-backups status --site=12 --format=json` with a known site ID. Confirm the next normal upload reaches the listener. Existing `backup_sent_at` values remain intact. Never infer a version or automatically requeue historical files to fill gaps.

## Configuration

All configuration is supplied in code via filters (for example in an mu-plugin). Nothing is written to `wp_options`.

> **Environment isolation:** Always use a distinct bucket or `s3_key_prefix` per environment (production, preprod, staging). Sharing the same bucket and prefix lets a site deletion in staging prune the matching `blog_id` prefix in production.

### `pv/ms-offsite-backups/s3_credentials`

Supply S3 bucket, region, and credentials from environment variables, constants, or a secrets vault. Secrets are never persisted to WordPress and cannot be serialized.

| Key | Type | Default | Meaning |
|-----|------|---------|---------|
| `bucket` | string | `''` (required) | Target S3 bucket name |
| `region` | string | `'us-east-1'` | AWS region |
| `access_key_id` | string | `''` (required) | IAM access key ID (`s3:PutObject`, `s3:AbortMultipartUpload`, `s3:ListBucket`, `s3:DeleteObject`) |
| `secret_access_key` | string | `''` (required) | IAM secret access key |
| `session_token` | string | `''` | Optional AWS STS session token |
| `endpoint` | string | `''` | Optional custom S3-compatible endpoint URL |
| `use_path_style` | bool | `false` | Force path-style requests (automatically enabled for dotted buckets over HTTPS, IP hosts, and localhost) |
| `storage_class` | string | `'GLACIER_IR'` | `x-amz-storage-class` header value (`''` to omit) |
| `server_side_encryption` | string | `'AES256'` | `x-amz-server-side-encryption` header (`''`, `'AES256'`, `'aws:kms'`, or `'aws:kms:dsse'`) |
| `request_timeout` | int | `120` | HTTP request timeout in seconds passed to `wp_remote_request()` |
| `multipart_threshold` | int | `5242880` (5 MiB) | Files larger than this threshold or one chunk use Multipart Upload (minimum 5 MiB) |
| `multipart_chunk_size` | int | `5242880` (5 MiB) | Multipart part size in bytes (minimum 5 MiB) |
| `http_max_retries` | int | `2` | Inline retries (with fresh SigV4 timestamps) for transient 429/5xx/transport errors |

```php
// wp-content/client-mu-plugins/offsite-backups-config.php
add_filter( 'pv/ms-offsite-backups/s3_credentials', static fn ( array $creds ): array => [
	'bucket'            => (string) getenv( 'OFFSITE_BACKUP_S3_BUCKET' ),
	'region'            => (string) ( getenv( 'OFFSITE_BACKUP_S3_REGION' ) ?: 'us-east-1' ),
	'access_key_id'     => (string) getenv( 'OFFSITE_BACKUP_S3_ACCESS_KEY' ),
	'secret_access_key' => (string) getenv( 'OFFSITE_BACKUP_S3_SECRET_KEY' ),
	'storage_class'     => 'GLACIER_IR',
] + $creds );
```

### `pv/ms-offsite-backups/config`

Configure queue behavior, budgets, cron cadence, and logging. Defaults enter at priority `0`.

| Key | Type | Default | Meaning |
|-----|------|---------|---------|
| `log_level` | int | `5` (error) | Minimum level emitted on `pv/ms-offsite-backups/log` (`1` debug … `8` emergency) |
| `batch_size` | int | `100` | Maximum queue items processed per run (`0` = unlimited) |
| `time_budget_seconds` | float | `45.0` | Maximum wall-clock seconds per cron run (`0.0` = unlimited) |
| `max_attempts` | int | `5` | Failed runs before an item moves to `failed` and stops retrying |
| `delete_cap_per_run` | int | `500` | Maximum deletes allowed in one run before parking deletes and alerting (`0` = disabled) |
| `lease_seconds` | int | `300` | Seconds per lease. The sender renews before each S3 attempt, including retries, during long source reads as bytes arrive, and before each `item_sent` action. It raises shorter leases to the filtered request timeout plus 15 seconds for the run and logs a warning. |
| `circuit_breaker_threshold` | int | `5` | Consecutive retryable failures in one run before aborting early (`0` = disabled); systemic auth/bucket errors trip immediately |
| `cron_enabled` | bool | `true` | Automatically schedule (or unschedule when `false`) the primary-site recurring cron event |
| `cron_schedule` | string | `'hourly'` | WP-Cron recurrence for `pv/ms-offsite-backups/process_queue` |
| `native_media_enabled` | bool | `true` | Enable built-in WordPress attachment listeners |
| `native_media_meta_key` | string | `'backup_sent_at'` | Attachment post meta key recording confirmed PUT Unix timestamps |
| `site_deletion_enabled` | bool | `true` | Queue `delete_prefix` on `wp_delete_site` |
| `s3_key_prefix` | string | `''` | Optional leading key prefix inside the bucket (`[a-zA-Z0-9._/-]`, e.g. `'prod/'`) |
| `s3` | array | `[]` | Optional inline S3 settings (merged before `pv/ms-offsite-backups/s3_credentials`) |

```php
add_filter( 'pv/ms-offsite-backups/config', static fn ( array $config ): array => [
	'batch_size'          => 200,
	'time_budget_seconds' => 60.0,
	'max_attempts'        => 5,
	'delete_cap_per_run'  => 500,
	'log_level'           => 4, // Warning and above.
] + $config );
```

## Hooks API

### Entry Points

Call these with `apply_filters()` (or `do_action()` when you do not need the return value).

#### `pv/ms-offsite-backups/queue_item`

Queues a single `put`, `delete`, or `delete_prefix` item. Returns the queue row ID (`int`) or `WP_Error`.

```php
$item_id = apply_filters(
	'pv/ms-offsite-backups/queue_item',
	null,
	[
		'blog_id'       => get_current_blog_id(),
		'relative_path' => 'gravity_forms/3-abc123/2026/12/receipt.pdf',
		'module'        => 'gravity_forms',
		'object_ref'    => 'entry:90210',
		'operation'     => 'put', // 'put' (default), 'delete', or 'delete_prefix'
	]
);
```

#### `pv/ms-offsite-backups/queue_many`

Bulk-queues a list of item arrays with atomic DB-level deduplication and opposite-intent superseding. Returns `array{queued: int, skipped: int, errors: list<WP_Error>}`.

```php
$result = apply_filters(
	'pv/ms-offsite-backups/queue_many',
	null,
	[
		[
			'blog_id'       => 12,
			'relative_path' => '2026/12/first.jpg',
			'module'        => 'portfolio',
			'object_ref'    => '101',
		],
		[
			'blog_id'       => 12,
			'relative_path' => '2026/12/second.jpg',
			'module'        => 'portfolio',
			'object_ref'    => '102',
		],
	]
);
```

#### `pv/ms-offsite-backups/queue_delete_prefix`

Queues a subsite's canonical uploads prefix (`wp-content/uploads/sites/<blog_id>/`) for deletion. Refuses the primary root site. Returns `int|WP_Error`.

```php
$item_id = apply_filters( 'pv/ms-offsite-backups/queue_delete_prefix', null, $blog_id, 'site_cleanup', 'site:' . $blog_id );
```

#### `pv/ms-offsite-backups/process_queue`

Drains the shared queue (also registered as the recurring network WP-Cron hook). Accepts optional run overrides and returns `RunResult|WP_Error`.

```php
$run = apply_filters(
	'pv/ms-offsite-backups/process_queue',
	null,
	[
		'batch_size'          => 100,
		'time_budget_seconds' => 45.0,
		'allow_mass_delete'   => false,
		'module'              => null,
	]
);
```

#### `pv/ms-offsite-backups/get_status`

Returns a `QueueStats` snapshot (`queued`, `processing`, `staleLeases`, `failed`, `total`, `oldestItemGmt`, `oldestItemAgeSeconds`, `byOperation`, `byModule`, `nextCronGmt`).

```php
$stats = apply_filters( 'pv/ms-offsite-backups/get_status', null );
```

#### `pv/ms-offsite-backups/resolve_s3_key`

Resolve the key that a PUT would enqueue today. Returns a string or `WP_Error`. Pass the same module and object reference used at enqueue if the `s3_key` filter uses them. Defaults are `native_media` and an empty reference. Supply the attachment ID for native uploads.

```php
$key = apply_filters( 'pv/ms-offsite-backups/resolve_s3_key', null, 12, '2026/12/photo.jpg', 'native_media', 42 );
// Default key is wp-content/uploads/sites/12/2026/12/photo.jpg.
```

The path is relative to that site's uploads directory. Leading and repeated slashes normalize as on enqueue. Dot segments, backslashes, control characters, URLs and invalid final keys fail validation. Only the main site's root on the primary network omits `sites/<blog_id>/`. The configured prefix and `s3_key` filter still apply. Keep custom filters deterministic and side-effect free. Use the supplied ID, since lookup does not switch blogs.

This read does not enqueue, open the file, fetch S3 credentials, contact S3 or check existence. Use the key stored in a receipt for historical uploads if mapping rules have changed.

#### `pv/ms-offsite-backups/get_site_status`

```php
$health = apply_filters( 'pv/ms-offsite-backups/get_site_status', null, 12 );
```

Returns the [site status](#site-status-json) array or a `WP_Error` with the documented error code. Both read filters require a positive integer blog ID or its exact decimal string without padding. A `null` return when using these examples means the hook is unavailable. Treat that as unknown.

#### `pv/ms-offsite-backups/requeue_failed`

Resets exhausted (`failed`) items back to `queued` with `attempts = 0`. Requires `id`, `module`, `blog_id`, or `all => true`. Returns `int|WP_Error`.

```php
$requeued = apply_filters( 'pv/ms-offsite-backups/requeue_failed', null, [ 'module' => 'native_media' ] );
```

#### `pv/ms-offsite-backups/create_tables`

Creates or upgrades the network queue table on demand (useful for mu-plugin and Composer deployments). Returns `bool`.

```php
do_action( 'pv/ms-offsite-backups/create_tables' );
```

#### `pv/ms-offsite-backups/native_media/requeue_attachment`

Deletes `backup_sent_at` and queues a fresh `put` for an attachment (even if an older upload is currently in flight). Useful for plugins that overwrite a file in place without changing `_wp_attached_file`.

```php
$item_id = apply_filters( 'pv/ms-offsite-backups/native_media/requeue_attachment', null, $attachment_id, get_current_blog_id() );
```

### Actions (Events & Alerting)

#### `pv/ms-offsite-backups/item_queued`

Fires when a new item is inserted (or a failed item is reset to queued) via `queue_item` / `queue_delete_prefix` (not on deduplicated no-ops or bulk `queue_many` inserts): `( int $item_id, int $blog_id, string $operation, string $module, string $object_ref, string $relative_path, string $s3_key )`.

#### `pv/ms-offsite-backups/item_sent/{module}` and `pv/ms-offsite-backups/item_sent`

After S3 confirms an operation, the sender passes `( QueueItem $item, SendResult $result )` to the module action first and the global action second, before removing the queue row. The sender renews the live lease before each action, so each gets a full lease period. An exception in a global observer never blocks module confirmation.

If renewal fails, the sender skips any remaining notifications. A PUT stays available for retry, so a module listener can see another confirmation. A fully confirmed delete or prefix delete can still count as successful and retire under the original token, even if one or both actions were skipped. This avoids writing another delete marker. A replacement worker's row is never retired by the old token.

Successful PUTs add three nullable fields to `SendResult`. Existing constructor arguments, `etag`, `completedAt` and delete counts remain available. The new fields default to `null` for legacy constructor calls and both delete operations.

| Property | `toArray()` key | PUT value |
|---|---|---|
| `versionId` | `version_id` | Opaque final response version, or `null` for a missing, blank or literal `null` header |
| `sizeBytes` | `size_bytes` | Integer payload length including zero for an empty object |
| `sha256` | `sha256` | 64 lowercase hex characters covering the exact payload in order |

The ETag is opaque. A receipt records a past confirmation. The recovery worker must independently verify that exact version still exists and matches the size and SHA-256. See [the idempotent consumer example](docs/guides/writing-a-module.md#persisting-put-receipts) for retries and observer failures.

```php
add_action(
	'pv/ms-offsite-backups/item_sent/gravity_forms',
	static function ( \PV\MsOffsiteBackups\Queue\QueueItem $item, \PV\MsOffsiteBackups\Sender\SendResult $result ): void {
		if ( 'put' !== $item->operation->value ) {
			return;
		}
		// Record $result->completedAt on your owning record using $item->blogId and $item->objectRef.
	},
	10,
	2
);
```

#### `pv/ms-offsite-backups/item_failed`

Fires when an attempt fails and the item is released to retry on the next run: `( QueueItem $item, WP_Error $error )`.

#### `pv/ms-offsite-backups/item_exhausted`

Fires when an item reaches `max_attempts` (default 5) or fails a permanent safety check and stops retrying. Wire your incident/alerting tool (such as Rollbar or Sentry) here:

```php
add_action(
	'pv/ms-offsite-backups/item_exhausted',
	static function ( \PV\MsOffsiteBackups\Queue\QueueItem $item, WP_Error $error ): void {
		if ( class_exists( '\Rollbar\Rollbar' ) ) {
			\Rollbar\Rollbar::error(
				'Offsite backup item exhausted retries',
				[
					'item'       => $item->toArray(),
					'error_code' => $error->get_error_code(),
					'error'      => $error->get_error_message(),
				]
			);
		}
	},
	10,
	2
);
```

#### `pv/ms-offsite-backups/delete_cap_exceeded`

Fires when queued or prefix deletes exceed `delete_cap_per_run` (default 500). Deletes are parked for the remainder of the run while `put` uploads continue: `( array $context, ?QueueItem $item )`.

```php
add_action(
	'pv/ms-offsite-backups/delete_cap_exceeded',
	static function ( array $context ): void {
		if ( class_exists( '\Rollbar\Rollbar' ) ) {
			\Rollbar\Rollbar::critical( 'Offsite backup delete safety cap exceeded', $context );
		}
	},
	10,
	1
);
```

#### `pv/ms-offsite-backups/circuit_opened`

Fires when a systemic S3 auth/bucket error or consecutive failure streak stops a run early without burning items' retry attempts: `( array $context, WP_Error $error, QueueItem $item )`.

#### `pv/ms-offsite-backups/run_completed`

Fires at the end of every completed `Sender::processQueue()` run (does not fire if credentials validation fails before the run starts): `( RunResult $run_result )`.

#### `pv/ms-offsite-backups/log`

Receives every log entry at or above `log_level`: `( string $level, string $message, array $context )`. The plugin never calls `error_log()`.

```php
add_action(
	'pv/ms-offsite-backups/log',
	static function ( string $level, string $message, array $context ): void {
		// Route to your site's structured logger.
	},
	10,
	3
);
```

### Extension Filters

- `pv/ms-offsite-backups/s3_key` `( string $key, int $blog_id, string $relative_path, string $module, string $object_ref )`: customize S3 object keys (default: `wp-content/uploads/sites/<blog_id>/<relative_path>` for subsites and `wp-content/uploads/<relative_path>` for the primary root site).
- `pv/ms-offsite-backups/resolve_file_path` `( string $local_path, QueueItem $item )`: customize how the sender resolves a local or stream-wrapper file path for a module.
- `pv/ms-offsite-backups/object_content_type` `( string $mime_type, QueueItem $item, string $local_path )`: override `Content-Type` for an uploaded file.
- `pv/ms-offsite-backups/put_object_options` `( array $options, QueueItem $item )`: add allowlisted `headers` (`x-amz-meta-*`, `cache-control`, `content-disposition`, `content-encoding`, `content-language`, `expires`, `x-amz-tagging`, SSE-KMS/SSE-C headers) to `PutObject` / `CreateMultipartUpload`.
- `pv/ms-offsite-backups/backfill_site_query_args` `( array $args )`: customize the `get_sites()` query used by `wp pv-ms-offsite-backups backfill --network` (supports `deleted`, `archived`, `public`, `spam`, `mature`, `network_id`, `site__in`, `site__not_in`, `network__in`, `network__not_in`, `orderby`, `order`).
- `pv/ms-offsite-backups/s3_pre_http_request` `( null|S3Response|WP_Error $pre, S3Request $request, int $attempt )`: intercept S3 HTTP transport (for custom HTTP adapters or automated testing).
- `pv/ms-offsite-backups/s3_retry_delay_ms` `( int $delay_ms, int $attempt )`: customize inline backoff delay for transient HTTP retries.

## WP-CLI

```sh
# Queue health, oldest item age, failed count, and cron schedule
wp pv-ms-offsite-backups status
wp pv-ms-offsite-backups status --by-module
wp pv-ms-offsite-backups status --format=json
wp pv-ms-offsite-backups status --site=12 --format=json

# Inspect queued, processing, or parked delete items
wp pv-ms-offsite-backups list --status=queued --operation=delete
wp pv-ms-offsite-backups list --operation=delete_prefix --format=json

# Seed attachments without backup_sent_at (safe to stop and rerun; includes archived sites)
wp pv-ms-offsite-backups backfill --network --batch-size=1000
wp pv-ms-offsite-backups backfill --site=42 --after-id=10000
wp pv-ms-offsite-backups backfill --network --dry-run

# Drain the queue manually (override 500-delete safety cap for planned cleanups)
wp pv-ms-offsite-backups process
wp pv-ms-offsite-backups process --batch-size=500 --time-budget=0
wp pv-ms-offsite-backups process --allow-mass-delete

# Inspect and requeue exhausted items
wp pv-ms-offsite-backups failed --limit=50
wp pv-ms-offsite-backups requeue --id=123
wp pv-ms-offsite-backups requeue --module=native_media
wp pv-ms-offsite-backups requeue --all

# Explicitly create or upgrade the network queue table (for mu-plugin deploys)
wp pv-ms-offsite-backups create-table
```

### Site status JSON

`status --site=12 --format=json` reads the shared table by exact indexed blog ID with no list limit, site switch or live-site restriction. This includes archived blogs, secondary networks and prefix jobs for removed IDs. A prefix job counts as one queue row regardless of key count. A `site` default under `pv-ms-offsite-backups status` in `wp-cli.yml` also selects read-only mode. An explicit flag takes precedence. With no selector in either place, the existing global output is unchanged.

On success (exit 0), `groups` contains one row per observed module and operation pair. Missing pairs have zero rows. `stale_leases` counts expired leases within `processing`. The total adds queued, processing and failed once each. `oldest_pending_gmt` is the earliest creation time in UTC among queued or processing rows, including stale ones. It is null when only failures remain or the queue is empty. An empty result has `groups: []` and zero counts. It says nothing about site existence or backup completeness.

```json
{
  "available": true,
  "blog_id": 12,
  "queued": 1001,
  "processing": 2,
  "stale_leases": 1,
  "failed": 1,
  "total": 1004,
  "oldest_pending_gmt": "2026-12-18 09:00:00",
  "groups": [
    {
      "module": "native_media",
      "operation": "put",
      "queued": 1001,
      "processing": 2,
      "stale_leases": 1,
      "failed": 1,
      "total": 1004,
      "oldest_pending_gmt": "2026-12-18 09:00:00"
    }
  ]
}
```

On failure (exit 1), read the JSON error from stdout. Codes are `invalid_blog_id` (null ID), `queue_schema_unavailable` (missing or incomplete schema or failed inspection) and `queue_query_failed` (failed aggregate). Treat all three as unavailable. The command does not create tables or schedule cron in scoped mode.

```json
{
  "available": false,
  "blog_id": 12,
  "error": {
    "code": "queue_schema_unavailable",
    "message": "The backup queue schema is missing or incomplete."
  }
}
```

## Guides (in source repository)

- `docs/guides/writing-a-module.md`: how downstream plugins enqueue files and record confirmations on top of the shared queue.
- `docs/guides/s3-and-restore.md`: S3 bucket setup, 90-day versioned lifecycle JSON, least-privilege IAM policy, and WordPress VIP restore runbook.
- [One-site prefix cleanup proposal](docs/guides/prefix-cleanup-proposal.md) describes a future design. This release adds no cleanup command.
- `docs/guides/releasing.md`: Composer and WordPress.org release workflows.

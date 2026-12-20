---
title: Writing a backup module
description: How downstream plugins and site integrations enqueue files, handle confirmations, and support deletes on top of the shared backup queue.
---

## Overview

Modules own discovery and confirmation state for their files. They never import an S3 SDK, hold AWS credentials, or send HTTP requests to S3. The shared queue and single sender handle batching, leases, retries, failure alerting, and S3 I/O.

Every integration uses only WordPress hooks under `pv/ms-offsite-backups/*`, so deactivating the backup plugin never causes fatal errors in downstream code.

## Contract

A module needs four pieces:

1. **A unique module identifier**: 1–64 lowercase alphanumeric, hyphen, or underscore characters (for example `gravity_forms`, `call_recordings`, or `portfolio`).
2. **Enqueue on create/update**: call `pv/ms-offsite-backups/queue_item` with `operation => 'put'`, passing the site ID, the path relative to that site's uploads directory, your module identifier, and an `object_ref` that lets you find the owning record later.
3. **Confirm on send**: listen on `pv/ms-offsite-backups/item_sent/<module>` and record `$result->completedAt` on your owning object.
4. **Enqueue on delete** (optional): call `pv/ms-offsite-backups/queue_item` with `operation => 'delete'` when your module removes a file. Deleting an entire site is already covered automatically by `delete_prefix` when the files live under `wp-content/uploads/sites/<blog_id>/`.

## Example module

```php
<?php
// Example: backing up uploaded files owned by a custom form plugin.

declare(strict_types=1);

namespace Acme\BackupModules;

use PV\MsOffsiteBackups\Queue\QueueItem;
use PV\MsOffsiteBackups\Sender\SendResult;

final class FormUploadsModule {

	public const string MODULE = 'form_uploads';

	public static function register(): void {
		add_action( 'acme_form_file_saved', [ self::class, 'onFileSaved' ], 10, 2 );
		add_action( 'acme_form_file_deleted', [ self::class, 'onFileDeleted' ], 10, 2 );
		add_action( 'pv/ms-offsite-backups/item_sent/' . self::MODULE, [ self::class, 'onItemSent' ], 10, 2 );
	}

	public static function onFileSaved( int $entry_id, string $absolute_path ): void {
		$relative = self::toUploadsRelativePath( $absolute_path );
		if ( null === $relative ) {
			return;
		}

		apply_filters(
			'pv/ms-offsite-backups/queue_item',
			null,
			[
				'blog_id'       => get_current_blog_id(),
				'relative_path' => $relative,
				'module'        => self::MODULE,
				'object_ref'    => 'entry:' . $entry_id,
				'operation'     => 'put',
			]
		);
	}

	public static function onFileDeleted( int $entry_id, string $absolute_path ): void {
		$relative = self::toUploadsRelativePath( $absolute_path );
		if ( null === $relative ) {
			return;
		}

		apply_filters(
			'pv/ms-offsite-backups/queue_item',
			null,
			[
				'blog_id'       => get_current_blog_id(),
				'relative_path' => $relative,
				'module'        => self::MODULE,
				'object_ref'    => 'entry:' . $entry_id,
				'operation'     => 'delete',
			]
		);
	}

	public static function onItemSent( QueueItem $item, SendResult $result ): void {
		if ( 'put' !== $item->operation->value ) {
			return;
		}

		$switched = is_multisite() && get_current_blog_id() !== $item->blogId;
		if ( $switched ) {
			switch_to_blog( $item->blogId );
		}

		try {
			// Persist $result->completedAt (Unix timestamp) against $item->objectRef.
			do_action( 'acme_form_backup_confirmed', $item->objectRef, $item->relativePath, $result->completedAt );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	private static function toUploadsRelativePath( string $absolute_path ): ?string {
		$basedir = rtrim( str_replace( '\\', '/', wp_get_upload_dir()['basedir'] ), '/' ) . '/';
		$clean   = str_replace( '\\', '/', $absolute_path );

		if ( ! str_starts_with( $clean, $basedir ) ) {
			return null;
		}

		$relative = ltrim( substr( $clean, strlen( $basedir ) ), '/' );

		return '' !== $relative ? $relative : null;
	}
}
```

## Persisting PUT receipts

Listen on the existing `pv/ms-offsite-backups/item_sent/{module}` action. For native media, the owner is the attachment ID in `$item->objectRef`. The sender may run on a different site. Use the item's blog ID and stored key, even if today's path mapping or attachment has changed. The confirmation covers the queued upload file, with no claim about generated derivatives or the rest of the site.

Provision a **consumer-owned** table per destination and environment. In this example the table is `{$wpdb->base_prefix}acme_media_receipts`, with a `receipt_id CHAR(64) PRIMARY KEY` and `payload LONGTEXT NOT NULL`. The unique ID hashes a JSON tuple so case, path boundaries and a null version stay distinct. A single atomic upsert makes repeated delivery of the same receipt safe. The table stores the original tuple too.

```php
use PV\MsOffsiteBackups\Queue\QueueItem;
use PV\MsOffsiteBackups\Sender\SendResult;

add_action(
	'pv/ms-offsite-backups/item_sent/native_media',
	static function ( QueueItem $item, SendResult $result ): void {
		if ( 'put' !== $item->operation->value ) {
			return;
		}

		global $wpdb;
		$receipt = $result->toArray();
		if ( ! isset( $receipt['size_bytes'], $receipt['sha256'] ) || ! array_key_exists( 'version_id', $receipt ) ) {
			return; // Older writer. Evidence is unknown.
		}

		$identity = [ $item->blogId, $item->module, $item->objectRef, $item->s3Key, $receipt['version_id'] ];
		$id       = hash( 'sha256', json_encode( $identity, JSON_THROW_ON_ERROR ) );
		$payload  = json_encode(
			[
				'blog_id'       => $item->blogId,
				'module'        => $item->module,
				'object_ref'    => $item->objectRef,
				'relative_path' => $item->relativePath,
			] + $receipt,
			JSON_THROW_ON_ERROR
		);

		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (receipt_id, payload) VALUES (%s, %s)
				 ON DUPLICATE KEY UPDATE payload = %s',
				$wpdb->base_prefix . 'acme_media_receipts',
				$id,
				$payload,
				$payload
			)
		);
		if ( false === $written ) {
			throw new RuntimeException( 'Could not persist media receipt for queue item ' . $item->id );
		}
	},
	20,
	2
);
```

For example, a three-byte file containing `abc` could produce this stored payload.

```json
{
  "blog_id": 12,
  "module": "native_media",
  "object_ref": "42",
  "relative_path": "2026/12/example.txt",
  "operation": "put",
  "s3_key": "wp-content/uploads/sites/12/2026/12/example.txt",
  "completed_at": 1797584400,
  "etag": "opaque-etag",
  "objects_deleted": 0,
  "version_id": "example-version",
  "size_bytes": 3,
  "sha256": "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad"
}
```

Design for **at-least-once** processing. An HTTP retry after a lost response or a worker restart before queue removal can upload again. Distinct versions get separate rows. A null version shares one unversioned slot for that owner and key. It cannot identify a specific version. Never substitute an ETag, timestamp or a lookup of the latest object.

The sender renews the live lease before the module action and again before the global action. All listeners on one action share that lease period. If the module action outlasts it, the sender skips the global action and leaves the PUT for retry. This can repeat the module action and create another S3 version. If this happens on every attempt, the next claim after `max_attempts` marks the item failed. Keep listeners short and defer slow work to the consumer.

The sender catches and logs exceptions around each action independently. An exception can skip later listeners on the same action. It does not undo the PUT, block the other action or direct the queue to retry persistence. A crash can also leave a confirmed object without an observed event. Monitor `pv/ms-offsite-backups/log`, alert on write failures and arrange independent reconciliation or durable retry in the consumer. Do not rely on an action as a durable event log.

Treat a receipt as evidence of bytes uploaded at that time. It cannot prove continued existence, completeness or recoverability. Missing historical receipts are **unknown**, even with `backup_sent_at`. Never automatically backfill or requeue to manufacture evidence. The external recovery worker verifies the exact version independently.

## Bulk backfills

For initial seeding, build batches of 500–1,000 items and pass them to `pv/ms-offsite-backups/queue_many`. The queue deduplicates active rows per `(blog_id, operation, s3_key)` in one query, making backfill commands safe to stop and rerun.

```php
$batch_result = apply_filters( 'pv/ms-offsite-backups/queue_many', null, $batch_items );
// $batch_result = [ 'queued' => 480, 'skipped' => 20, 'errors' => [] ]
```

## Custom file locations or S3 keys

- If your module stores files outside `wp_get_upload_dir()['basedir']`, filter `pv/ms-offsite-backups/resolve_file_path` (checking `$item->module`) to return the readable local or stream-wrapper path.
- If your module needs a custom S3 key layout, filter `pv/ms-offsite-backups/s3_key` (checking `$module`). Keeping files under `wp-content/uploads/sites/<blog_id>/...` lets site-deletion prefix pruning clean them up automatically alongside native media.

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

## Bulk backfills

For initial seeding, build batches of 500–1,000 items and pass them to `pv/ms-offsite-backups/queue_many`. The queue deduplicates active rows per `(blog_id, operation, s3_key)` in one query, making backfill commands safe to stop and rerun.

```php
$batch_result = apply_filters( 'pv/ms-offsite-backups/queue_many', null, $batch_items );
// $batch_result = [ 'queued' => 480, 'skipped' => 20, 'errors' => [] ]
```

## Custom file locations or S3 keys

- If your module stores files outside `wp_get_upload_dir()['basedir']`, filter `pv/ms-offsite-backups/resolve_file_path` (checking `$item->module`) to return the readable local or stream-wrapper path.
- If your module needs a custom S3 key layout, filter `pv/ms-offsite-backups/s3_key` (checking `$module`). Keeping files under `wp-content/uploads/sites/<blog_id>/...` lets site-deletion prefix pruning clean them up automatically alongside native media.

<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Modules;

use PV\MsOffsiteBackups\Config;
use PV\MsOffsiteBackups\Logger;
use PV\MsOffsiteBackups\Multisite;
use PV\MsOffsiteBackups\Queue\Operation;
use PV\MsOffsiteBackups\Queue\QueueApi;
use PV\MsOffsiteBackups\Queue\QueueItem;
use PV\MsOffsiteBackups\Schema;
use PV\MsOffsiteBackups\Sender\SendResult;
use WP_Error;
use WP_Post;

/**
 * Built-in module for native WordPress attachments (`_wp_attached_file`).
 *
 * Uses the same public hook contract as downstream modules:
 * - Backs up the original file in `_wp_attached_file` only (no resized variants).
 * - Records confirmation timestamp in the `backup_sent_at` attachment post meta.
 * - Queues uploads on `add_attachment` / `_wp_attached_file` addition.
 * - Clears `backup_sent_at` and queues the new file when `_wp_attached_file` changes.
 * - Queues an S3 delete on permanent attachment deletion (`delete_attachment`),
 *   unless another attachment on the same site still references the same file.
 * - Provides resumable, keyset-paginated backfill for large multisite networks.
 */
final class NativeMedia {

	public const string MODULE = 'native_media';

	public const string ATTACHED_FILE_META_KEY = '_wp_attached_file';

	/**
	 * Registers the attachment confirmation post meta on `init`.
	 */
	public static function registerMeta(): void {
		$config = Config::get();

		if ( ! $config->nativeMediaEnabled ) {
			return;
		}

		register_post_meta(
			'attachment',
			$config->nativeMediaMetaKey,
			[
				'type'              => 'integer',
				'description'       => 'Unix timestamp of the confirmed offsite backup upload.',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => 'absint',
				'auth_callback'     => static fn (): bool => current_user_can( 'manage_network' ),
			]
		);
	}

	/**
	 * Queues a newly inserted attachment if `_wp_attached_file` is present.
	 */
	public static function onAddAttachment( int $attachment_id ): void {
		if ( ! Config::get()->nativeMediaEnabled ) {
			return;
		}

		self::queueAttachmentUpload( $attachment_id );
	}

	/**
	 * Queues an attachment whose `_wp_attached_file` meta is added after post insert.
	 */
	public static function onAddedPostMeta( int $meta_id, int $object_id, string $meta_key, mixed $meta_value ): void {
		unset( $meta_id );

		if ( ! Config::get()->nativeMediaEnabled || self::ATTACHED_FILE_META_KEY !== $meta_key ) {
			return;
		}

		if ( $object_id <= 0 || 'attachment' !== get_post_type( $object_id ) ) {
			return;
		}

		self::queueAttachmentUpload( $object_id, $meta_value );
	}

	/**
	 * Clears `backup_sent_at` and queues the new file when `_wp_attached_file`
	 * changes (for example after an image edit or file replacement).
	 */
	public static function onUpdatedPostMeta( int $meta_id, int $object_id, string $meta_key, mixed $meta_value ): void {
		unset( $meta_id );

		if ( ! Config::get()->nativeMediaEnabled || self::ATTACHED_FILE_META_KEY !== $meta_key ) {
			return;
		}

		if ( $object_id <= 0 || 'attachment' !== get_post_type( $object_id ) ) {
			return;
		}

		delete_post_meta( $object_id, Config::get()->nativeMediaMetaKey );
		self::queueAttachmentUpload( $object_id, $meta_value );
	}

	/**
	 * Queues an S3 delete before WordPress removes the attachment's metadata,
	 * skipping the delete if another attachment on this site still points to the
	 * same file (common with media-translation plugins).
	 */
	public static function onDeleteAttachment( int $attachment_id ): void {
		if ( ! Config::get()->nativeMediaEnabled ) {
			return;
		}

		$raw_path = get_post_meta( $attachment_id, self::ATTACHED_FILE_META_KEY, true );
		$relative = self::relativePathFromAttachedFile( $raw_path );

		if ( null === $relative ) {
			return;
		}

		if ( is_string( $raw_path ) && self::isFileSharedByAnotherAttachment( $attachment_id, $raw_path, $relative ) ) {
			return;
		}

		$result = apply_filters(
			'pv/ms-offsite-backups/queue_item',
			null,
			[
				'blog_id'       => get_current_blog_id(),
				'relative_path' => $relative,
				'module'        => self::MODULE,
				'object_ref'    => (string) $attachment_id,
				'operation'     => Operation::Delete->value,
			]
		);

		if ( $result instanceof WP_Error ) {
			Logger::logWpError( $result );
		}
	}

	/**
	 * Public hook callback for `pv/ms-offsite-backups/native_media/requeue_attachment`.
	 *
	 * Supports both `apply_filters( hook, null, $attachment_id, $blog_id )` and
	 * `do_action( hook, $attachment_id, $blog_id )`.
	 */
	public static function filterRequeueAttachment( mixed $result, mixed $arg1 = null, mixed $arg2 = null ): int|WP_Error {
		// When called via do_action( hook, $attachment_id, $blog_id ), $result
		// carries the attachment ID and $arg1 carries the optional blog ID.
		if ( is_numeric( $result ) ) {
			$resolved_id   = (int) $result;
			$resolved_blog = is_numeric( $arg1 ) && (int) $arg1 > 0 ? (int) $arg1 : get_current_blog_id();
		} else {
			$resolved_id   = is_numeric( $arg1 ) ? (int) $arg1 : 0;
			$resolved_blog = is_numeric( $arg2 ) && (int) $arg2 > 0 ? (int) $arg2 : get_current_blog_id();
		}

		if ( $resolved_id <= 0 ) {
			return new WP_Error( 'invalid_attachment_id', 'Attachment ID must be a positive integer.' );
		}

		return Multisite::withSite(
			$resolved_blog,
			static function () use ( $resolved_id, $resolved_blog ): int|WP_Error {
				if ( 'attachment' !== get_post_type( $resolved_id ) ) {
					return new WP_Error( 'attachment_not_found', 'Attachment does not exist.', [ 'attachment_id' => $resolved_id ] );
				}

				$raw_path = get_post_meta( $resolved_id, self::ATTACHED_FILE_META_KEY, true );
				$relative = self::relativePathFromAttachedFile( $raw_path );

				if ( null === $relative ) {
					return new WP_Error( 'missing_attached_file', 'Attachment has no _wp_attached_file value.', [ 'attachment_id' => $resolved_id ] );
				}

				delete_post_meta( $resolved_id, Config::get()->nativeMediaMetaKey );

				$queued = apply_filters(
					'pv/ms-offsite-backups/queue_item',
					null,
					[
						'blog_id'       => $resolved_blog,
						'relative_path' => $relative,
						'module'        => self::MODULE,
						'object_ref'    => (string) $resolved_id,
						'operation'     => Operation::Put->value,
					]
				);

				return is_int( $queued ) || $queued instanceof WP_Error
					? $queued
					: new WP_Error( 'queue_failed', 'Could not enqueue attachment.' );
			}
		);
	}

	/**
	 * Records `backup_sent_at` after S3 confirms a native media PUT.
	 *
	 * Verifies that the attachment still exists, still points to the uploaded
	 * path, and has no newer queued PUT waiting for an in-place replacement.
	 */
	public static function onItemSent( QueueItem $item, SendResult $result ): void {
		if ( Operation::Put !== $item->operation ) {
			return;
		}

		$attachment_id = (int) $item->objectRef;

		if ( $attachment_id <= 0 ) {
			return;
		}

		// If a newer queued PUT arrived for this exact key while this upload
		// was in flight (for example via requeue_attachment on an in-place
		// replacement), leave backup_sent_at clear until the replacement sends.
		$dedupe_key = \PV\MsOffsiteBackups\Queue\QueueTable::dedupeKey(
			$item->blogId,
			Operation::Put,
			$item->module,
			$item->s3Key
		);
		$wpdb       = Schema::db();
		$pending    = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE queued_dedupe_key = %s AND id <> %d LIMIT 1',
				Schema::queueTable(),
				$dedupe_key,
				$item->id
			)
		);

		if ( null !== $pending ) {
			return;
		}

		Multisite::withSite(
			$item->blogId,
			static function () use ( $attachment_id, $item, $result ): void {
				$post = get_post( $attachment_id );

				if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
					return;
				}

				$current_relative = self::relativePathFromAttachedFile(
					get_post_meta( $attachment_id, self::ATTACHED_FILE_META_KEY, true )
				);

				if ( $current_relative !== $item->relativePath ) {
					return;
				}

				update_post_meta( $attachment_id, Config::get()->nativeMediaMetaKey, $result->completedAt );
			}
		);
	}

	/**
	 * Backfills one site in keyset-paginated batches (`ID > $last_id`), queuing
	 * every attachment that has `_wp_attached_file` and does not yet have the
	 * confirmation meta (`backup_sent_at`). Safe to stop and rerun.
	 *
	 * @param null|callable(array{blog_id: int, scanned: int, queued: int, skipped: int, last_id: int, errors: int}): void $on_batch
	 *
	 * @return array{blog_id: int, scanned: int, queued: int, skipped: int, last_id: int, errors: int}
	 */
	public static function backfillSite(
		int $blog_id,
		int $batch_size = 500,
		int $after_id = 0,
		bool $dry_run = false,
		?callable $on_batch = null,
	): array {
		$batch_size = max( 1, min( 5000, $batch_size ) );
		$meta_key   = Config::get()->nativeMediaMetaKey;

		return Multisite::withSite(
			$blog_id,
			static function () use ( $blog_id, $batch_size, $after_id, $dry_run, $on_batch, $meta_key ): array {
				$wpdb    = Schema::db();
				$last_id = max( 0, $after_id );
				$scanned = 0;
				$queued  = 0;
				$skipped = 0;
				$errors  = 0;

				while ( true ) {
					/** @var list<array{ID: string, file_path: string}> $rows */
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT p.ID, pm_file.meta_value AS file_path
							 FROM %i AS p
							 INNER JOIN %i AS pm_file
							   ON pm_file.post_id = p.ID AND pm_file.meta_key = %s
							 LEFT JOIN %i AS pm_sent
							   ON pm_sent.post_id = p.ID AND pm_sent.meta_key = %s
							 WHERE p.post_type = 'attachment'
							   AND p.ID > %d
							   AND pm_file.meta_value <> ''
							   AND pm_sent.meta_id IS NULL
							 ORDER BY p.ID ASC
							 LIMIT %d",
							$wpdb->posts,
							$wpdb->postmeta,
							self::ATTACHED_FILE_META_KEY,
							$wpdb->postmeta,
							$meta_key,
							$last_id,
							$batch_size
						),
						ARRAY_A
					);

					if ( [] === $rows ) {
						break;
					}

					$batch_items = [];

					foreach ( $rows as $row ) {
						$attachment_id = (int) $row['ID'];
						$last_id       = $attachment_id;
						$scanned++;

						$relative = self::relativePathFromAttachedFile( $row['file_path'] );

						if ( null === $relative ) {
							$skipped++;
							continue;
						}

						$batch_items[] = [
							'blog_id'       => $blog_id,
							'relative_path' => $relative,
							'module'        => self::MODULE,
							'object_ref'    => (string) $attachment_id,
							'operation'     => Operation::Put->value,
						];
					}

					if ( $dry_run ) {
						$queued += count( $batch_items );
					} elseif ( [] !== $batch_items ) {
						$batch_result = QueueApi::enqueueMany( $batch_items );
						$queued      += $batch_result['queued'];
						$skipped     += $batch_result['skipped'];
						$errors      += count( $batch_result['errors'] );

						foreach ( $batch_result['errors'] as $error ) {
							Logger::logWpError( $error );
						}
					}

					if ( null !== $on_batch ) {
						$on_batch(
							[
								'blog_id' => $blog_id,
								'scanned' => $scanned,
								'queued'  => $queued,
								'skipped' => $skipped,
								'last_id' => $last_id,
								'errors'  => $errors,
							]
						);
					}

					// Keep query log bounded on long CLI backfills.
					$wpdb->queries = [];

					if ( count( $rows ) < $batch_size ) {
						break;
					}
				}

				return [
					'blog_id' => $blog_id,
					'scanned' => $scanned,
					'queued'  => $queued,
					'skipped' => $skipped,
					'last_id' => $last_id,
					'errors'  => $errors,
				];
			}
		);
	}

	/**
	 * Normalizes a raw `_wp_attached_file` meta value into an uploads-relative
	 * path. Rejects URLs and absolute paths outside the site's uploads directory.
	 */
	public static function relativePathFromAttachedFile( mixed $raw_value ): ?string {
		if ( ! is_string( $raw_value ) ) {
			return null;
		}

		$path = trim( str_replace( '\\', '/', $raw_value ) );

		if ( '' === $path ) {
			return null;
		}

		// Reject scheme URLs (e.g. https://...) and protocol-relative URLs.
		if ( 1 === preg_match( '#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $path ) || str_starts_with( $path, '//' ) ) {
			return null;
		}

		$upload_dir = wp_get_upload_dir();
		$basedir    = rtrim( str_replace( '\\', '/', $upload_dir['basedir'] ), '/' ) . '/';

		if ( str_starts_with( $path, $basedir ) ) {
			$path = substr( $path, strlen( $basedir ) );
		} elseif ( str_starts_with( $path, '/' ) || 1 === preg_match( '#^[a-zA-Z]:/#', $path ) ) {
			// Absolute filesystem path outside the site's uploads directory.
			return null;
		}

		$path = ltrim( $path, '/' );

		return '' !== $path ? $path : null;
	}

	private static function isFileSharedByAnotherAttachment( int $attachment_id, string $raw_path, string $relative ): bool {
		$wpdb = Schema::db();

		$other_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT pm.post_id FROM %i AS pm INNER JOIN %i AS p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value IN (%s, %s) AND pm.post_id <> %d AND p.post_type = %s LIMIT 1',
				$wpdb->postmeta,
				$wpdb->posts,
				self::ATTACHED_FILE_META_KEY,
				$raw_path,
				$relative,
				$attachment_id,
				'attachment'
			)
		);

		return null !== $other_id;
	}

	private static function queueAttachmentUpload( int $attachment_id, mixed $raw_meta_value = null ): void {
		$raw_path = $raw_meta_value ?? get_post_meta( $attachment_id, self::ATTACHED_FILE_META_KEY, true );

		$relative = self::relativePathFromAttachedFile( $raw_path );

		if ( null === $relative ) {
			return;
		}

		$result = apply_filters(
			'pv/ms-offsite-backups/queue_item',
			null,
			[
				'blog_id'       => get_current_blog_id(),
				'relative_path' => $relative,
				'module'        => self::MODULE,
				'object_ref'    => (string) $attachment_id,
				'operation'     => Operation::Put->value,
			]
		);

		if ( $result instanceof WP_Error ) {
			Logger::logWpError( $result );
		}
	}
}

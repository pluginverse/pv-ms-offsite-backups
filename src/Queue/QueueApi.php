<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Queue;

use PV\MsOffsiteBackups\Logger;
use PV\MsOffsiteBackups\Modules\NativeMedia;
use WP_Error;

/**
 * Public entry points for adding items to the shared backup queue, inspecting
 * queue health, and requeuing failed items.
 *
 * Modules and downstream code call these through `pv/ms-offsite-backups/*`
 * filters/actions rather than coupling directly to internal classes.
 *
 * @phpstan-import-type SiteStatus from QueueTable
 */
final class QueueApi {

	/**
	 * Validates and queues one backup operation (`put`, `delete`, or `delete_prefix`).
	 *
	 * @return int|WP_Error Queue item ID on success, or WP_Error on validation/DB failure.
	 */
	public static function enqueueItem(
		int $blog_id,
		string $relative_path,
		string $module,
		string|int $object_ref = '',
		Operation|string $operation = Operation::Put,
	): int|WP_Error {
		$prepared = self::prepareItem( $blog_id, $relative_path, $module, $object_ref, $operation );

		if ( $prepared instanceof WP_Error ) {
			return $prepared;
		}

		$queued = QueueTable::enqueue(
			$prepared['blog_id'],
			$prepared['operation'],
			$prepared['module'],
			$prepared['object_ref'],
			$prepared['relative_path'],
			$prepared['s3_key']
		);

		if ( $queued instanceof WP_Error ) {
			Logger::logWpError( $queued );

			return $queued;
		}

		// Fire item_queued only when a new row was created or a failed row reset.
		if ( $queued['created'] ) {
			do_action(
				'pv/ms-offsite-backups/item_queued',
				$queued['id'],
				$prepared['blog_id'],
				$prepared['operation']->value,
				$prepared['module'],
				$prepared['object_ref'],
				$prepared['relative_path'],
				$prepared['s3_key']
			);
		}

		return $queued['id'];
	}

	/**
	 * Validates and queues a subsite's full uploads prefix for deletion.
	 *
	 * @return int|WP_Error Queue item ID or WP_Error.
	 */
	public static function enqueueDeletePrefix(
		int $blog_id,
		string $module = 'site_cleanup',
		string|int $object_ref = '',
	): int|WP_Error {
		$prefix = PathResolver::buildSitePrefix( $blog_id );

		if ( $prefix instanceof WP_Error ) {
			return $prefix;
		}

		return self::enqueueItem(
			blog_id: $blog_id,
			relative_path: $prefix,
			module: $module,
			object_ref: '' === (string) $object_ref ? 'site:' . $blog_id : $object_ref,
			operation: Operation::DeletePrefix
		);
	}

	/**
	 * Validates and bulk-queues a batch of item arrays, continuing past invalid
	 * entries and returning counts plus per-item validation errors.
	 *
	 * @param array<mixed> $items
	 *
	 * @return array{queued: int, skipped: int, errors: list<WP_Error>}
	 */
	public static function enqueueMany( array $items ): array {
		$valid  = [];
		$errors = [];

		foreach ( $items as $entry ) {
			if ( ! is_array( $entry ) ) {
				$errors[] = new WP_Error( 'invalid_item', 'Queue item entry must be an array.' );
				continue;
			}

			$prepared = self::prepareItemFromArray( $entry );

			if ( $prepared instanceof WP_Error ) {
				$errors[] = $prepared;
				continue;
			}

			$valid[] = $prepared;
		}

		$result = QueueTable::enqueueBatch( $valid );

		return [
			'queued'  => $result['queued'],
			'skipped' => $result['skipped'],
			'errors'  => [ ...$errors, ...$result['errors'] ],
		];
	}

	/**
	 * Filter callback for `pv/ms-offsite-backups/queue_item`.
	 *
	 * Call with `apply_filters( 'pv/ms-offsite-backups/queue_item', null, $item )`
	 * or `do_action( 'pv/ms-offsite-backups/queue_item', $item )`.
	 */
	public static function filterQueueItem( mixed $result, mixed $item = null ): int|WP_Error {
		$payload = is_array( $item ) ? $item : ( is_array( $result ) ? $result : null );

		if ( null === $payload ) {
			return new WP_Error( 'invalid_item', 'Queue item payload must be an array.' );
		}

		$prepared = self::prepareItemFromArray( $payload );

		if ( $prepared instanceof WP_Error ) {
			return $prepared;
		}

		return self::enqueueItem(
			blog_id: $prepared['blog_id'],
			relative_path: $prepared['relative_path'],
			module: $prepared['module'],
			object_ref: $prepared['object_ref'],
			operation: $prepared['operation']
		);
	}

	/**
	 * Filter callback for `pv/ms-offsite-backups/queue_many`.
	 *
	 * @return array{queued: int, skipped: int, errors: list<WP_Error>}
	 */
	public static function filterQueueMany( mixed $result, mixed $items = null ): array {
		$payload = is_array( $items ) ? $items : ( is_array( $result ) ? $result : [] );

		return self::enqueueMany( $payload );
	}

	/**
	 * Filter callback for `pv/ms-offsite-backups/queue_delete_prefix`.
	 *
	 * Supports both `apply_filters( hook, null, $blog_id, $module, $object_ref )`
	 * and `do_action( hook, $blog_id, $module, $object_ref )`.
	 */
	public static function filterQueueDeletePrefix(
		mixed $result,
		mixed $arg1 = null,
		mixed $arg2 = null,
		mixed $arg3 = null,
	): int|WP_Error {
		// Detect `do_action( hook, $blog_id, $module, $object_ref )` when the
		// first argument is numeric and the second is not a blog ID.
		if ( is_numeric( $result ) && ! is_numeric( $arg1 ) ) {
			$resolved_blog_id = (int) $result;
			$module           = $arg1;
			$object_ref       = $arg2;
		} else {
			$resolved_blog_id = is_numeric( $arg1 ) ? (int) $arg1 : 0;
			$module           = $arg2;
			$object_ref       = $arg3;
		}

		return self::enqueueDeletePrefix(
			blog_id: $resolved_blog_id,
			module: is_string( $module ) && '' !== trim( $module ) ? $module : 'site_cleanup',
			object_ref: is_string( $object_ref ) || is_int( $object_ref ) ? $object_ref : ''
		);
	}

	/**
	 * Computes the same key as a PUT without looking up the file or enqueueing it.
	 */
	public static function filterResolveS3Key(
		mixed $result,
		mixed $blog_id = null,
		mixed $relative_path = null,
		mixed $module = NativeMedia::MODULE,
		mixed $object_ref = '',
	): string|WP_Error {
		unset( $result );
		$id = self::parseBlogId( $blog_id );
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		if ( ! is_string( $relative_path ) || ! is_string( $module ) || ( ! is_string( $object_ref ) && ! is_int( $object_ref ) ) ) {
			return new WP_Error( 'invalid_item', 'Expected a path, module name and string or integer object reference.' );
		}

		$item = self::prepareItem( $id, $relative_path, $module, $object_ref, Operation::Put );

		// Do not echo raw paths or invalid custom keys back to the caller.
		return $item instanceof WP_Error
			? new WP_Error( $item->get_error_code(), $item->get_error_message() )
			: $item['s3_key'];
	}

	/**
	 * @return SiteStatus|WP_Error
	 */
	public static function filterGetSiteStatus( mixed $result, mixed $blog_id = null ): array|WP_Error {
		unset( $result );
		$id = self::parseBlogId( $blog_id );

		return $id instanceof WP_Error ? $id : QueueTable::siteStats( $id );
	}

	/** Reject missing, lossy and overflowing scopes instead of falling back to another site. */
	private static function parseBlogId( mixed $value ): int|WP_Error {
		if ( is_string( $value ) && (string) (int) $value === $value ) {
			$value = (int) $value;
		}

		return is_int( $value ) && $value > 0
			? $value
			: new WP_Error( 'invalid_blog_id', 'Site ID must be a positive integer.' );
	}

	/**
	 * Filter callback for `pv/ms-offsite-backups/get_status`.
	 */
	public static function filterGetStatus( mixed $result = null ): QueueStats {
		unset( $result );

		return QueueTable::stats();
	}

	/**
	 * Filter callback for `pv/ms-offsite-backups/requeue_failed`.
	 *
	 * Accepts an optional selector array: `id`, `module`, `blog_id`, or `all => true`.
	 */
	public static function filterRequeueFailed( mixed $result, mixed $args = null ): int|WP_Error {
		$selector = is_array( $args ) ? $args : ( is_array( $result ) ? $result : [] );

		$id      = isset( $selector['id'] ) && is_numeric( $selector['id'] ) ? (int) $selector['id'] : null;
		$module  = isset( $selector['module'] ) && is_string( $selector['module'] ) && '' !== trim( $selector['module'] ) ? trim( $selector['module'] ) : null;
		$blog_id = isset( $selector['blog_id'] ) && is_numeric( $selector['blog_id'] ) ? (int) $selector['blog_id'] : null;
		$all     = ! empty( $selector['all'] );

		if ( null === $id && null === $module && null === $blog_id && ! $all ) {
			return new WP_Error(
				'missing_requeue_selector',
				'Specify at least one selector (id, module, blog_id) or all => true to requeue failed items.'
			);
		}

		return QueueTable::requeueFailed( $id, $module, $blog_id );
	}

	/**
	 * Validates a raw item array into a normalized record ready for storage.
	 *
	 * @param array<mixed> $entry
	 *
	 * @return array{
	 *     blog_id: int,
	 *     operation: Operation,
	 *     module: string,
	 *     object_ref: string,
	 *     relative_path: string,
	 *     s3_key: string,
	 * }|WP_Error
	 */
	private static function prepareItemFromArray( array $entry ): array|WP_Error {
		$blog_id       = isset( $entry['blog_id'] ) && is_numeric( $entry['blog_id'] ) ? (int) $entry['blog_id'] : get_current_blog_id();
		$relative_path = isset( $entry['relative_path'] ) && is_string( $entry['relative_path'] ) ? $entry['relative_path'] : '';
		$module        = isset( $entry['module'] ) && is_string( $entry['module'] ) ? $entry['module'] : '';
		$object_ref    = isset( $entry['object_ref'] ) && ( is_string( $entry['object_ref'] ) || is_int( $entry['object_ref'] ) ) ? $entry['object_ref'] : '';
		$operation     = $entry['operation'] ?? Operation::Put;

		if ( ! $operation instanceof Operation && ! is_string( $operation ) ) {
			return new WP_Error( 'invalid_operation', 'Queue operation must be a valid operation name.' );
		}

		return self::prepareItem( $blog_id, $relative_path, $module, $object_ref, $operation );
	}

	/**
	 * @return array{
	 *     blog_id: int,
	 *     operation: Operation,
	 *     module: string,
	 *     object_ref: string,
	 *     relative_path: string,
	 *     s3_key: string,
	 * }|WP_Error
	 */
	private static function prepareItem(
		int $blog_id,
		string $relative_path,
		string $module,
		string|int $object_ref,
		Operation|string $operation,
	): array|WP_Error {
		$resolved_op = Operation::fromMixed( $operation );

		if ( ! $resolved_op instanceof Operation ) {
			return new WP_Error( 'invalid_operation', 'Unsupported backup queue operation.', [ 'operation' => $operation ] );
		}

		$clean_module = trim( $module );

		if ( '' === $clean_module || strlen( $clean_module ) > 64 || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $clean_module ) ) {
			return new WP_Error(
				'invalid_module',
				'Module name must be 1-64 lowercase alphanumeric, hyphen, or underscore characters.',
				[ 'module' => $module ]
			);
		}

		$clean_ref = trim( (string) $object_ref );

		if ( strlen( $clean_ref ) > 191 ) {
			return new WP_Error( 'invalid_object_ref', 'Object reference must not exceed 191 characters.' );
		}

		if ( Operation::DeletePrefix === $resolved_op ) {
			$prefix_error = PathResolver::validateDeletePrefix( $relative_path, $blog_id );

			if ( $prefix_error instanceof WP_Error ) {
				return $prefix_error;
			}

			return [
				'blog_id'       => $blog_id,
				'operation'     => $resolved_op,
				'module'        => $clean_module,
				'object_ref'    => $clean_ref,
				'relative_path' => $relative_path,
				's3_key'        => $relative_path,
			];
		}

		$normalized_path = PathResolver::normalizeRelativePath( $relative_path );

		if ( $normalized_path instanceof WP_Error ) {
			return $normalized_path;
		}

		$s3_key = PathResolver::buildObjectKey( $blog_id, $normalized_path, $clean_module, $clean_ref );

		if ( $s3_key instanceof WP_Error ) {
			return $s3_key;
		}

		return [
			'blog_id'       => $blog_id,
			'operation'     => $resolved_op,
			'module'        => $clean_module,
			'object_ref'    => $clean_ref,
			'relative_path' => $normalized_path,
			's3_key'        => $s3_key,
		];
	}
}

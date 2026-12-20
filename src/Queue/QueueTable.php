<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Queue;

use PV\MsOffsiteBackups\Cron;
use PV\MsOffsiteBackups\Schema;
use WP_Error;

/**
 * Repository for the network-wide shared backup queue table.
 *
 * Concurrency & ordering guarantees:
 * - `queued` rows carry a unique SHA-256 `queued_dedupe_key` (`blog_id`,
 *   `operation`, `module`, `s3_key`) enforced by MySQL, so concurrent producers
 *   never create duplicate queued rows while an in-flight `processing` row
 *   (`queued_dedupe_key = NULL`) still allows a follow-up `queued` row for
 *   in-place file replacements.
 * - Superseding obsolete `queued` and `failed` rows happens only AFTER the
 *   replacement row is secured in the database so a failed insert never drops
 *   the prior intent.
 * - `nextRunnable()` skips any row whose `(blog_id, s3_key)` currently has
 *   another row holding a live `processing` lease, serializing PUT and DELETE
 *   operations on the same object key.
 * - Workers claim rows with an atomic lease (`lease_token` + `lease_until_gmt`),
 *   renew leases during long uploads/listings, and verify lease ownership on
 *   every state transition.
 *
 * @phpstan-type SiteGroup array{
 *     module: string, operation: string, queued: int, processing: int, stale_leases: int,
 *     failed: int, total: int, oldest_pending_gmt: ?string
 * }
 * @phpstan-type SiteStatus array{
 *     available: true, blog_id: int, queued: int, processing: int, stale_leases: int,
 *     failed: int, total: int, oldest_pending_gmt: ?string, groups: list<SiteGroup>
 * }
 */
final class QueueTable {

	/**
	 * Atomically inserts or deduplicates one validated item in the queue.
	 *
	 * @return array{id: int, created: bool}|WP_Error
	 */
	public static function enqueue(
		int $blog_id,
		Operation $operation,
		string $module,
		string $object_ref,
		string $relative_path,
		string $s3_key,
	): array|WP_Error {
		$wpdb       = Schema::db();
		$table      = Schema::queueTable();
		$now        = self::now();
		$dedupe_key = self::dedupeKey( $blog_id, $operation, $module, $s3_key );

		// If an identical queued row already exists, clear any superseded
		// opposite-intent rows first (for example, a PUT that intervened while
		// another DELETE was processing) and return the existing queued ID.
		$existing_id = self::findQueuedIdByDedupeKey( $dedupe_key );

		if ( null !== $existing_id ) {
			$superseded = self::supersedeConflicting( $blog_id, $operation, $s3_key, $existing_id );

			if ( $superseded instanceof WP_Error ) {
				return $superseded;
			}

			return [ 'id' => $existing_id, 'created' => false ];
		}

		// For PUT, if an identical item previously exhausted retries, reset it
		// in place once we verify no concurrent insert claimed its dedupe key.
		if ( Operation::Put === $operation ) {
			$failed_id = self::findFailedId( $blog_id, $operation, $module, $s3_key );

			if ( null !== $failed_id ) {
				$suppressed = $wpdb->suppress_errors();
				$updated    = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET status = %s, queued_dedupe_key = %s, object_ref = %s, relative_path = %s, attempts = 0, last_error_code = %s, last_error_message = %s, lease_token = %s, lease_until_gmt = NULL, updated_gmt = %s WHERE id = %d AND status = %s',
						$table,
						QueueStatus::Queued->value,
						$dedupe_key,
						$object_ref,
						$relative_path,
						'',
						'',
						'',
						$now,
						$failed_id,
						QueueStatus::Failed->value
					) ?? ''
				);
				$last_error = $wpdb->last_error;
				$wpdb->suppress_errors( $suppressed );

				if ( false === $updated ) {
					if ( self::isDuplicateKeyError( $last_error ) ) {
						$winner = self::findQueuedIdByDedupeKey( $dedupe_key );

						if ( null !== $winner ) {
							self::supersedeConflicting( $blog_id, $operation, $s3_key, $winner );

							return [ 'id' => $winner, 'created' => false ];
						}
					}

					return new WP_Error( 'db_error', 'Could not reset failed backup queue item.', [ 'detail' => $last_error ] );
				}

				if ( $updated > 0 ) {
					$superseded = self::supersedeConflicting( $blog_id, $operation, $s3_key, $failed_id );

					if ( $superseded instanceof WP_Error ) {
						return $superseded;
					}

					return [ 'id' => $failed_id, 'created' => true ];
				}
			}
		}

		// Insert the replacement row BEFORE removing conflicting older rows so
		// a failed insert never loses the previously accepted queue entry.
		$suppressed = $wpdb->suppress_errors();
		$inserted   = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (blog_id, operation, module, object_ref, relative_path, s3_key, queued_dedupe_key, status, attempts, last_error_code, last_error_message, lease_token, lease_until_gmt, created_gmt, updated_gmt) VALUES (%d, %s, %s, %s, %s, %s, %s, %s, 0, %s, %s, %s, NULL, %s, %s)',
				$table,
				$blog_id,
				$operation->value,
				$module,
				$object_ref,
				$relative_path,
				$s3_key,
				$dedupe_key,
				QueueStatus::Queued->value,
				'',
				'',
				'',
				$now,
				$now
			) ?? ''
		);
		$last_error = $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );

		if ( false === $inserted ) {
			return new WP_Error( 'db_error', 'Could not insert backup queue item.', [ 'detail' => $last_error ] );
		}

		if ( 0 === $inserted ) {
			$winner = self::findQueuedIdByDedupeKey( $dedupe_key );

			if ( null !== $winner ) {
				self::supersedeConflicting( $blog_id, $operation, $s3_key, $winner );

				return [ 'id' => $winner, 'created' => false ];
			}

			return new WP_Error( 'db_error', 'Could not insert or locate deduplicated backup queue item.' );
		}

		$new_id     = (int) $wpdb->insert_id;
		$superseded = self::supersedeConflicting( $blog_id, $operation, $s3_key, $new_id );

		if ( $superseded instanceof WP_Error ) {
			return $superseded;
		}

		return [ 'id' => $new_id, 'created' => true ];
	}

	/**
	 * Bulk-inserts pre-validated items using database-enforced `INSERT IGNORE`
	 * deduplication on `queued_dedupe_key`, superseding conflicting `queued` or
	 * `failed` DELETE rows after successful bulk PUT inserts.
	 *
	 * @param list<array{
	 *     blog_id: int,
	 *     operation: Operation,
	 *     module: string,
	 *     object_ref: string,
	 *     relative_path: string,
	 *     s3_key: string,
	 * }> $items
	 *
	 * @return array{queued: int, skipped: int, errors: list<WP_Error>}
	 */
	public static function enqueueBatch( array $items ): array {
		$queued  = 0;
		$skipped = 0;
		$errors  = [];

		if ( [] === $items ) {
			return [ 'queued' => $queued, 'skipped' => $skipped, 'errors' => $errors ];
		}

		$wpdb  = Schema::db();
		$table = Schema::queueTable();
		$now   = self::now();

		/** @var array<string, list<array{blog_id: int, operation: Operation, module: string, object_ref: string, relative_path: string, s3_key: string}>> $groups */
		$groups = [];

		foreach ( $items as $item ) {
			$group_key              = $item['blog_id'] . ':' . $item['operation']->value;
			$groups[ $group_key ][] = $item;
		}

		foreach ( $groups as $group_items ) {
			$blog_id   = $group_items[0]['blog_id'];
			$operation = $group_items[0]['operation'];

			// Non-PUT operations are processed individually with full superseding.
			if ( Operation::Put !== $operation ) {
				foreach ( $group_items as $item ) {
					$result = self::enqueue(
						$item['blog_id'],
						$item['operation'],
						$item['module'],
						$item['object_ref'],
						$item['relative_path'],
						$item['s3_key']
					);

					if ( $result instanceof WP_Error ) {
						$errors[] = $result;
					} elseif ( $result['created'] ) {
						$queued++;
					} else {
						$skipped++;
					}
				}
				continue;
			}

			// Deduplicate within the incoming batch by exact dedupe hash.
			/** @var array<string, array{blog_id: int, operation: Operation, module: string, object_ref: string, relative_path: string, s3_key: string}> $unique */
			$unique = [];

			foreach ( $group_items as $item ) {
				$hash = self::dedupeKey( $item['blog_id'], $item['operation'], $item['module'], $item['s3_key'] );
				if ( isset( $unique[ $hash ] ) ) {
					$skipped++;
					continue;
				}
				$unique[ $hash ] = $item;
			}

			$tuples = [];
			$keys   = [];

			foreach ( $unique as $dedupe_key => $item ) {
				$tuple = $wpdb->prepare(
					'(%d, %s, %s, %s, %s, %s, %s, %s, 0, %s, %s, %s, NULL, %s, %s)',
					$item['blog_id'],
					$item['operation']->value,
					$item['module'],
					$item['object_ref'],
					$item['relative_path'],
					$item['s3_key'],
					$dedupe_key,
					QueueStatus::Queued->value,
					'',
					'',
					'',
					$now,
					$now
				);

				if ( is_string( $tuple ) ) {
					$tuples[] = $tuple;
					$keys[]   = $item['s3_key'];
				}
			}

			if ( [] === $tuples ) {
				continue;
			}

			$table_sql = $wpdb->prepare( '%i', $table );

			if ( null === $table_sql ) {
				$errors[] = new WP_Error( 'db_error', 'Failed to prepare batch queue insert.' );
				continue;
			}

			$values_sql = implode( ', ', $tuples );
			$suppressed = $wpdb->suppress_errors();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table identifier and every VALUES tuple are individually prepared above.
			$inserted   = $wpdb->query( "INSERT IGNORE INTO {$table_sql} (blog_id, operation, module, object_ref, relative_path, s3_key, queued_dedupe_key, status, attempts, last_error_code, last_error_message, lease_token, lease_until_gmt, created_gmt, updated_gmt) VALUES {$values_sql}" );
			$last_error = $wpdb->last_error;
			$wpdb->suppress_errors( $suppressed );

			if ( false === $inserted ) {
				$errors[] = new WP_Error( 'db_error', 'Failed to bulk-insert backup queue items.', [ 'detail' => $last_error ] );
				continue;
			}

			$inserted_count = (int) $inserted;
			$queued        += $inserted_count;
			$skipped       += count( $tuples ) - $inserted_count;

			// Supersede conflicting queued/failed DELETE rows and stale failed
			// PUT rows for all keys now safely present as queued PUTs.
			foreach ( array_values( array_unique( $keys ) ) as $s3_key ) {
				$wpdb->query(
					$wpdb->prepare(
						'DELETE FROM %i WHERE blog_id = %d AND s3_key = %s AND ((operation = %s AND status IN (%s, %s)) OR (operation = %s AND status = %s))',
						$table,
						$blog_id,
						$s3_key,
						Operation::Delete->value,
						QueueStatus::Queued->value,
						QueueStatus::Failed->value,
						Operation::Put->value,
						QueueStatus::Failed->value
					) ?? ''
				);
			}
		}

		return [ 'queued' => $queued, 'skipped' => $skipped, 'errors' => $errors ];
	}

	public static function get( int $id ): ?QueueItem {
		if ( $id <= 0 ) {
			return null;
		}

		$wpdb = Schema::db();
		$row  = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::queueTable(), $id ),
			ARRAY_A
		);

		return is_array( $row ) ? QueueItem::fromRow( $row ) : null;
	}

	/**
	 * Oldest runnable item with `id > $after_id` whose `(blog_id, s3_key)` does
	 * not currently have another row holding a live `processing` lease.
	 *
	 * Setting `$puts_only = true` drains only `put` operations (used after the
	 * delete safety cap trips so backups keep running while deletes are parked).
	 */
	public static function nextRunnable( int $after_id = 0, ?string $module = null, bool $puts_only = false ): ?QueueItem {
		$wpdb        = Schema::db();
		$table       = Schema::queueTable();
		$now         = self::now();
		$module_val  = null !== $module ? trim( $module ) : '';
		$puts_flag   = $puts_only ? 1 : 0;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT q.* FROM %i AS q
				 WHERE q.id > %d
				   AND (q.status = %s OR (q.status = %s AND q.lease_until_gmt < %s))
				   AND (%s = %s OR q.module = %s)
				   AND (%d = 0 OR q.operation = %s)
				   AND NOT EXISTS (
				     SELECT 1 FROM %i AS p
				     WHERE p.blog_id = q.blog_id
				       AND p.s3_key = q.s3_key
				       AND p.status = %s
				       AND p.lease_until_gmt >= %s
				       AND p.id <> q.id
				   )
				 ORDER BY q.id ASC
				 LIMIT 1',
				$table,
				max( 0, $after_id ),
				QueueStatus::Queued->value,
				QueueStatus::Processing->value,
				$now,
				$module_val,
				'',
				$module_val,
				$puts_flag,
				Operation::Put->value,
				$table,
				QueueStatus::Processing->value,
				$now
			),
			ARRAY_A
		);

		return is_array( $row ) ? QueueItem::fromRow( $row ) : null;
	}

	/**
	 * Atomically claims a runnable item, clearing `queued_dedupe_key` so newer
	 * queued intents for the same key can coexist, incrementing attempts, and
	 * assigning a unique lease token.
	 */
	public static function claim( int $id, int $lease_seconds ): ?string {
		$wpdb  = Schema::db();
		$now   = self::now();
		$lease = self::now( max( 1, $lease_seconds ) );
		$token = bin2hex( random_bytes( 16 ) );

		$suppressed = $wpdb->suppress_errors();
		$updated    = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, queued_dedupe_key = NULL, attempts = attempts + 1, lease_token = %s, lease_until_gmt = %s, updated_gmt = %s WHERE id = %d AND (status = %s OR (status = %s AND lease_until_gmt < %s))',
				Schema::queueTable(),
				QueueStatus::Processing->value,
				$token,
				$lease,
				$now,
				$id,
				QueueStatus::Queued->value,
				QueueStatus::Processing->value,
				$now
			) ?? ''
		);
		$wpdb->suppress_errors( $suppressed );

		return 1 === $updated ? $token : null;
	}

	/**
	 * Extends a live lease for the current worker. MySQL can report zero affected
	 * rows for an unchanged timestamp, but a failed UPDATE must stop the worker.
	 */
	public static function renewLease( int $id, string $lease_token, int $lease_seconds ): bool {
		$wpdb  = Schema::db();
		$now   = self::now();
		$lease = self::now( max( 1, $lease_seconds ) );

		$suppressed = $wpdb->suppress_errors();
		$updated    = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET lease_until_gmt = %s, updated_gmt = %s WHERE id = %d AND status = %s AND lease_token = %s AND lease_until_gmt >= %s',
				Schema::queueTable(),
				$lease,
				$now,
				$id,
				QueueStatus::Processing->value,
				$lease_token,
				$now
			) ?? ''
		);
		$wpdb->suppress_errors( $suppressed );

		return 1 === $updated || ( 0 === $updated && self::holdsLease( $id, $lease_token ) );
	}

	/**
	 * Checks whether this worker still owns the active lease for an item.
	 */
	public static function holdsLease( int $id, string $lease_token ): bool {
		$wpdb = Schema::db();
		$row  = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND status = %s AND lease_token = %s AND lease_until_gmt >= %s LIMIT 1',
				Schema::queueTable(),
				$id,
				QueueStatus::Processing->value,
				$lease_token,
				self::now()
			)
		);

		return null !== $row;
	}

	/**
	 * Removes an item once S3 confirms the operation, verifying lease ownership.
	 */
	public static function deleteWithLease( int $id, string $lease_token ): bool {
		$wpdb       = Schema::db();
		$suppressed = $wpdb->suppress_errors();
		$deleted    = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE id = %d AND status = %s AND lease_token = %s',
				Schema::queueTable(),
				$id,
				QueueStatus::Processing->value,
				$lease_token
			) ?? ''
		);
		$wpdb->suppress_errors( $suppressed );

		return 1 === $deleted;
	}

	/**
	 * Returns a failed item to `queued` for retry on the next run while keeping
	 * its incremented attempt count and recording the error details. If a newer
	 * queued row already exists for the same key, removes this superseded row.
	 */
	public static function releaseForRetry(
		QueueItem $item,
		string $lease_token,
		string $error_code,
		string $error_message,
	): bool {
		$wpdb       = Schema::db();
		$dedupe_key = self::dedupeKey( $item->blogId, $item->operation, $item->module, $item->s3Key );

		$suppressed = $wpdb->suppress_errors();
		$updated    = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, queued_dedupe_key = %s, last_error_code = %s, last_error_message = %s, lease_token = %s, lease_until_gmt = NULL, updated_gmt = %s WHERE id = %d AND status = %s AND lease_token = %s',
				Schema::queueTable(),
				QueueStatus::Queued->value,
				$dedupe_key,
				substr( $error_code, 0, 100 ),
				$error_message,
				'',
				self::now(),
				$item->id,
				QueueStatus::Processing->value,
				$lease_token
			) ?? ''
		);
		$last_error = $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );

		if ( false === $updated && self::isDuplicateKeyError( $last_error ) ) {
			return self::deleteWithLease( $item->id, $lease_token );
		}

		return 1 === $updated;
	}

	/**
	 * Returns an item to `queued` without burning an attempt (for planned pauses
	 * such as hitting the delete cap, time budget, or circuit breaker).
	 */
	public static function releaseWithoutPenalty( QueueItem $item, string $lease_token ): bool {
		$wpdb       = Schema::db();
		$dedupe_key = self::dedupeKey( $item->blogId, $item->operation, $item->module, $item->s3Key );

		$suppressed = $wpdb->suppress_errors();
		$updated    = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, queued_dedupe_key = %s, attempts = CASE WHEN attempts > 0 THEN attempts - 1 ELSE 0 END, lease_token = %s, lease_until_gmt = NULL, updated_gmt = %s WHERE id = %d AND status = %s AND lease_token = %s',
				Schema::queueTable(),
				QueueStatus::Queued->value,
				$dedupe_key,
				'',
				self::now(),
				$item->id,
				QueueStatus::Processing->value,
				$lease_token
			) ?? ''
		);
		$last_error = $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );

		if ( false === $updated && self::isDuplicateKeyError( $last_error ) ) {
			return self::deleteWithLease( $item->id, $lease_token );
		}

		return 1 === $updated;
	}

	/**
	 * Marks an item permanently failed (exhausted retries or safety rejection) so
	 * it stops retrying until explicitly requeued.
	 */
	public static function markFailed(
		int $id,
		string $lease_token,
		string $error_code,
		string $error_message,
	): bool {
		$wpdb       = Schema::db();
		$suppressed = $wpdb->suppress_errors();
		$updated    = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, queued_dedupe_key = NULL, last_error_code = %s, last_error_message = %s, lease_token = %s, lease_until_gmt = NULL, updated_gmt = %s WHERE id = %d AND status = %s AND lease_token = %s',
				Schema::queueTable(),
				QueueStatus::Failed->value,
				substr( $error_code, 0, 100 ),
				$error_message,
				'',
				self::now(),
				$id,
				QueueStatus::Processing->value,
				$lease_token
			) ?? ''
		);
		$wpdb->suppress_errors( $suppressed );

		return 1 === $updated;
	}

	/**
	 * Counts runnable single-object delete items currently pending in the queue.
	 */
	public static function countPendingDeletes( ?string $module = null ): int {
		$wpdb = Schema::db();

		if ( null !== $module && '' !== $module ) {
			$count = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE operation = %s AND module = %s AND (status = %s OR (status = %s AND lease_until_gmt < %s))',
					Schema::queueTable(),
					Operation::Delete->value,
					$module,
					QueueStatus::Queued->value,
					QueueStatus::Processing->value,
					self::now()
				)
			);
		} else {
			$count = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE operation = %s AND (status = %s OR (status = %s AND lease_until_gmt < %s))',
					Schema::queueTable(),
					Operation::Delete->value,
					QueueStatus::Queued->value,
					QueueStatus::Processing->value,
					self::now()
				)
			);
		}

		return is_numeric( $count ) ? (int) $count : 0;
	}

	/**
	 * Resets matching `failed` items back to `queued` with 0 attempts so they
	 * retry on the next run. If an equivalent `queued` row already exists, the
	 * stale `failed` duplicate is deleted instead of violating uniqueness.
	 *
	 * @return int|WP_Error Number of items requeued.
	 */
	public static function requeueFailed( ?int $id = null, ?string $module = null, ?int $blog_id = null ): int|WP_Error {
		$wpdb     = Schema::db();
		$items    = self::listItems( QueueStatus::Failed, null, 1000, $module, $blog_id, $id );
		$requeued = 0;
		$now      = self::now();
		$table    = Schema::queueTable();

		foreach ( $items as $item ) {
			$dedupe_key = self::dedupeKey( $item->blogId, $item->operation, $item->module, $item->s3Key );

			$suppressed = $wpdb->suppress_errors();
			$updated    = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET status = %s, queued_dedupe_key = %s, attempts = 0, last_error_code = %s, last_error_message = %s, lease_token = %s, lease_until_gmt = NULL, updated_gmt = %s WHERE id = %d AND status = %s',
					$table,
					QueueStatus::Queued->value,
					$dedupe_key,
					'',
					'',
					'',
					$now,
					$item->id,
					QueueStatus::Failed->value
				) ?? ''
			);
			$last_error = $wpdb->last_error;
			$wpdb->suppress_errors( $suppressed );

			if ( false === $updated ) {
				if ( self::isDuplicateKeyError( $last_error ) ) {
					$wpdb->query(
						$wpdb->prepare(
							'DELETE FROM %i WHERE id = %d AND status = %s',
							$table,
							$item->id,
							QueueStatus::Failed->value
						) ?? ''
					);
					continue;
				}

				return new WP_Error( 'db_error', 'Could not requeue failed item.', [ 'detail' => $last_error ] );
			}

			if ( $updated > 0 ) {
				$requeued++;
			}
		}

		return $requeued;
	}

	/**
	 * Lists exhausted (`failed`) items for inspection.
	 *
	 * @return list<QueueItem>
	 */
	public static function listFailed( int $limit = 50, ?string $module = null, ?int $blog_id = null ): array {
		return self::listItems( QueueStatus::Failed, null, $limit, $module, $blog_id );
	}

	/**
	 * Lists queue items filtered by optional status, operation, module, site, or ID.
	 *
	 * @return list<QueueItem>
	 */
	public static function listItems(
		?QueueStatus $status = null,
		?Operation $operation = null,
		int $limit = 50,
		?string $module = null,
		?int $blog_id = null,
		?int $id = null,
	): array {
		$wpdb          = Schema::db();
		$table         = Schema::queueTable();
		$limit         = max( 1, min( 1000, $limit ) );
		$status_val    = $status instanceof QueueStatus ? $status->value : '';
		$operation_val = $operation instanceof Operation ? $operation->value : '';
		$module_val    = null !== $module ? trim( $module ) : '';
		$id_val        = null !== $id && $id > 0 ? $id : 0;
		$blog_val      = null !== $blog_id && $blog_id > 0 ? $blog_id : 0;

		/** @var list<array<string, mixed>> $rows */
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				 WHERE (%s = %s OR status = %s)
				   AND (%s = %s OR operation = %s)
				   AND (%d = 0 OR id = %d)
				   AND (%s = %s OR module = %s)
				   AND (%d = 0 OR blog_id = %d)
				 ORDER BY id ASC
				 LIMIT %d',
				$table,
				$status_val,
				'',
				$status_val,
				$operation_val,
				'',
				$operation_val,
				$id_val,
				$id_val,
				$module_val,
				'',
				$module_val,
				$blog_val,
				$blog_val,
				$limit
			),
			ARRAY_A
		);

		$items = [];

		foreach ( $rows as $row ) {
			$item = QueueItem::fromRow( $row );

			if ( $item instanceof QueueItem ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * One indexed snapshot, including jobs for archived or removed blogs on any
	 * network. Stale leases are a subset of processing, as in global status.
	 *
	 * @return SiteStatus|WP_Error
	 */
	public static function siteStats( int $blog_id ): array|WP_Error {
		$table = Schema::queueTable();
		if ( ! Schema::schemaIsComplete( $table ) ) {
			return new WP_Error( 'queue_schema_unavailable', 'The backup queue schema is missing or incomplete.', $blog_id );
		}

		$wpdb       = Schema::db();
		$suppressed = $wpdb->suppress_errors();
		try {
			// get_results() alone can turn a failed or filtered query into an empty list.
			$count = $wpdb->query(
				$wpdb->prepare(
					"SELECT module, operation, COUNT(*) AS total,
						SUM(status = 'queued') AS queued,
						SUM(status = 'processing') AS processing,
						SUM(status = 'processing' AND lease_until_gmt < %s) AS stale_leases,
						SUM(status = 'failed') AS failed,
						MIN(CASE WHEN status IN ('queued', 'processing') THEN created_gmt END) AS oldest_pending_gmt
					FROM %i FORCE INDEX (blog_op_key)
					WHERE blog_id = %d
					GROUP BY module, operation ORDER BY module, operation",
					self::now(),
					$table,
					$blog_id
				) ?? ''
			);
			if ( ! is_int( $count ) || '' !== $wpdb->last_error ) {
				return new WP_Error( 'queue_query_failed', 'Could not read the site backup queue.', $blog_id );
			}
			/** @var list<object{module: string, operation: string, queued: string, processing: string, stale_leases: string, failed: string, total: string, oldest_pending_gmt: ?string}> $rows */
			$rows = $wpdb->last_result;
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}

		$groups = [];
		$oldest = null;
		foreach ( $rows as $row ) {
			$pending = $row->oldest_pending_gmt;
			if ( null !== $pending && ( null === $oldest || $pending < $oldest ) ) {
				$oldest = $pending;
			}
			$groups[] = [
				'module'             => $row->module,
				'operation'          => $row->operation,
				'queued'             => (int) $row->queued,
				'processing'         => (int) $row->processing,
				'stale_leases'       => (int) $row->stale_leases,
				'failed'             => (int) $row->failed,
				'total'              => (int) $row->total,
				'oldest_pending_gmt' => $pending,
			];
		}

		return [
			'available'          => true,
			'blog_id'            => $blog_id,
			'queued'             => array_sum( array_column( $groups, 'queued' ) ),
			'processing'         => array_sum( array_column( $groups, 'processing' ) ),
			'stale_leases'       => array_sum( array_column( $groups, 'stale_leases' ) ),
			'failed'             => array_sum( array_column( $groups, 'failed' ) ),
			'total'              => array_sum( array_column( $groups, 'total' ) ),
			'oldest_pending_gmt' => $oldest,
			'groups'             => $groups,
		];
	}

	/**
	 * Aggregates queue health metrics across the entire network.
	 */
	public static function stats(): QueueStats {
		$wpdb  = Schema::db();
		$table = Schema::queueTable();
		$now   = self::now();

		$queued     = 0;
		$processing = 0;
		$failed     = 0;

		/** @var list<array{status: string, cnt: string}> $status_rows */
		$status_rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT status, COUNT(*) AS cnt FROM %i GROUP BY status', $table ),
			ARRAY_A
		);

		foreach ( $status_rows as $row ) {
			$count = (int) $row['cnt'];
			match ( $row['status'] ) {
				QueueStatus::Queued->value     => $queued = $count,
				QueueStatus::Processing->value => $processing = $count,
				QueueStatus::Failed->value     => $failed = $count,
				default                        => null,
			};
		}

		$stale_raw = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status = %s AND lease_until_gmt < %s',
				$table,
				QueueStatus::Processing->value,
				$now
			)
		);
		$stale_leases = is_numeric( $stale_raw ) ? (int) $stale_raw : 0;

		$oldest_raw = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MIN(created_gmt) FROM %i WHERE status IN (%s, %s)',
				$table,
				QueueStatus::Queued->value,
				QueueStatus::Processing->value
			)
		);
		$oldest_gmt = is_string( $oldest_raw ) ? $oldest_raw : null;
		$oldest_age = null;

		if ( null !== $oldest_gmt ) {
			$oldest_ts  = strtotime( $oldest_gmt . ' UTC' );
			$oldest_age = false !== $oldest_ts ? max( 0, time() - $oldest_ts ) : null;
		}

		$by_operation = [
			Operation::Put->value          => 0,
			Operation::Delete->value       => 0,
			Operation::DeletePrefix->value => 0,
		];

		/** @var list<array{operation: string, cnt: string}> $op_rows */
		$op_rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT operation, COUNT(*) AS cnt FROM %i GROUP BY operation', $table ),
			ARRAY_A
		);

		foreach ( $op_rows as $row ) {
			$by_operation[ $row['operation'] ] = (int) $row['cnt'];
		}

		/** @var array<string, array{queued: int, processing: int, failed: int}> $by_module */
		$by_module = [];

		/** @var list<array{module: string, status: string, cnt: string}> $mod_rows */
		$mod_rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT module, status, COUNT(*) AS cnt FROM %i GROUP BY module, status', $table ),
			ARRAY_A
		);

		foreach ( $mod_rows as $row ) {
			$mod = $row['module'];
			$by_module[ $mod ] ??= [
				'queued'     => 0,
				'processing' => 0,
				'failed'     => 0,
			];
			$count = (int) $row['cnt'];

			match ( $row['status'] ) {
				QueueStatus::Queued->value     => $by_module[ $mod ]['queued'] = $count,
				QueueStatus::Processing->value => $by_module[ $mod ]['processing'] = $count,
				QueueStatus::Failed->value     => $by_module[ $mod ]['failed'] = $count,
				default                        => null,
			};
		}

		return new QueueStats(
			queued: $queued,
			processing: $processing,
			staleLeases: $stale_leases,
			failed: $failed,
			total: $queued + $processing + $failed,
			oldestItemGmt: $oldest_gmt,
			oldestItemAgeSeconds: $oldest_age,
			byOperation: $by_operation,
			byModule: $by_module,
			nextCronGmt: Cron::nextScheduledGmt(),
		);
	}

	/**
	 * Current GMT timestamp string, or shifted by `$offset_seconds`.
	 */
	public static function now( int $offset_seconds = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset_seconds );
	}

	/**
	 * Byte-exact SHA-256 identity hash for `queued` row deduplication.
	 */
	public static function dedupeKey( int $blog_id, Operation $operation, string $module, string $s3_key ): string {
		return hash( 'sha256', $blog_id . "\0" . $operation->value . "\0" . $module . "\0" . $s3_key );
	}

	/**
	 * Removes conflicting `queued` and `failed` rows that are made obsolete by
	 * a newly secured operation (leaving `$keep_id` and any `processing` rows
	 * intact).
	 */
	private static function supersedeConflicting(
		int $blog_id,
		Operation $operation,
		string $s3_key,
		int $keep_id,
	): int|WP_Error {
		$wpdb       = Schema::db();
		$table      = Schema::queueTable();
		$suppressed = $wpdb->suppress_errors();

		if ( Operation::Delete === $operation ) {
			$result = $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE blog_id = %d AND operation = %s AND s3_key = %s AND status IN (%s, %s) AND id <> %d',
					$table,
					$blog_id,
					Operation::Put->value,
					$s3_key,
					QueueStatus::Queued->value,
					QueueStatus::Failed->value,
					$keep_id
				) ?? ''
			);
		} elseif ( Operation::Put === $operation ) {
			$result = $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE blog_id = %d AND operation = %s AND s3_key = %s AND status IN (%s, %s) AND id <> %d',
					$table,
					$blog_id,
					Operation::Delete->value,
					$s3_key,
					QueueStatus::Queued->value,
					QueueStatus::Failed->value,
					$keep_id
				) ?? ''
			);
		} else {
			$result = $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE blog_id = %d AND operation IN (%s, %s) AND status IN (%s, %s) AND id <> %d',
					$table,
					$blog_id,
					Operation::Put->value,
					Operation::Delete->value,
					QueueStatus::Queued->value,
					QueueStatus::Failed->value,
					$keep_id
				) ?? ''
			);
		}

		$last_error = $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );

		if ( false === $result ) {
			return new WP_Error( 'db_error', 'Could not supersede conflicting backup queue items.', [ 'detail' => $last_error ] );
		}

		return (int) $result;
	}

	private static function findQueuedIdByDedupeKey( string $dedupe_key ): ?int {
		$wpdb = Schema::db();

		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE queued_dedupe_key = %s LIMIT 1',
				Schema::queueTable(),
				$dedupe_key
			)
		);

		return is_numeric( $id ) ? (int) $id : null;
	}

	private static function findFailedId( int $blog_id, Operation $operation, string $module, string $s3_key ): ?int {
		$wpdb = Schema::db();

		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE blog_id = %d AND operation = %s AND module = %s AND s3_key = %s AND status = %s ORDER BY id ASC LIMIT 1',
				Schema::queueTable(),
				$blog_id,
				$operation->value,
				$module,
				$s3_key,
				QueueStatus::Failed->value
			)
		);

		return is_numeric( $id ) ? (int) $id : null;
	}

	private static function isDuplicateKeyError( string $error ): bool {
		return str_contains( $error, 'Duplicate entry' ) || str_contains( $error, 'UNIQUE constraint failed' );
	}
}

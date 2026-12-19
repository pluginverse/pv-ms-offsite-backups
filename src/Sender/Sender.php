<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Sender;

use PV\MsOffsiteBackups\Config;
use PV\MsOffsiteBackups\Logger;
use PV\MsOffsiteBackups\LogLevel;
use PV\MsOffsiteBackups\Multisite;
use PV\MsOffsiteBackups\Queue\Operation;
use PV\MsOffsiteBackups\Queue\PathResolver;
use PV\MsOffsiteBackups\Queue\QueueItem;
use PV\MsOffsiteBackups\Queue\QueueTable;
use PV\MsOffsiteBackups\S3\S3Client;
use PV\MsOffsiteBackups\S3\S3Credentials;
use Throwable;
use WP_Error;

/**
 * Single S3 sender that drains the network-wide backup queue within a batch
 * limit, wall-clock time budget, per-run delete safety cap, and systemic
 * failure circuit breaker.
 *
 * Modules never communicate with S3 directly: they enqueue items and listen for
 * `pv/ms-offsite-backups/item_sent` (or `item_sent/{module}`) after S3 confirms
 * the operation.
 *
 * When the delete safety cap trips, only delete operations are parked for the
 * remainder of the run while `put` backups continue draining across the network.
 */
final class Sender {

	/**
	 * S3 auth/bucket errors that indicate systemic misconfiguration or expired
	 * credentials rather than a per-file failure; trip the circuit breaker
	 * immediately and release the item without burning its retry budget.
	 */
	private const array SYSTEMIC_ERROR_CODES = [
		's3_expiredtoken',
		's3_invalidtoken',
		's3_tokenrefreshrequired',
		's3_invalidaccesskeyid',
		's3_signaturedoesnotmatch',
		's3_nosuchbucket',
	];

	/**
	 * Hook callback for `pv/ms-offsite-backups/process_queue`.
	 *
	 * Works with zero arguments (WP-Cron / `do_action`) and with an options array
	 * via `apply_filters( 'pv/ms-offsite-backups/process_queue', null, $options )`.
	 */
	public static function handleProcessQueue( mixed $result = null, mixed $options = [] ): RunResult|WP_Error {
		$resolved = is_array( $options ) && [] !== $options
			? $options
			: ( is_array( $result ) ? $result : [] );

		return self::processQueue( $resolved );
	}

	/**
	 * Drains the shared queue according to config defaults and per-run overrides.
	 *
	 * Supported `$options` keys:
	 * - `batch_size` (int, `0` = unlimited)
	 * - `time_budget_seconds` (float, `0.0` = unlimited)
	 * - `allow_mass_delete` (bool, default `false`)
	 * - `module` (?string, limit processing to one module)
	 *
	 * @param array<mixed> $options
	 */
	public static function processQueue( array $options = [] ): RunResult|WP_Error {
		$started = microtime( true );
		$config  = Config::get();

		$batch_size = isset( $options['batch_size'] ) && is_numeric( $options['batch_size'] ) && (int) $options['batch_size'] >= 0
			? (int) $options['batch_size']
			: $config->batchSize;

		$raw_budget = isset( $options['time_budget_seconds'] ) && is_numeric( $options['time_budget_seconds'] ) && (float) $options['time_budget_seconds'] >= 0.0
			? (float) $options['time_budget_seconds']
			: $config->timeBudgetSeconds;

		$allow_mass_delete = isset( $options['allow_mass_delete'] ) && is_bool( $options['allow_mass_delete'] ) && $options['allow_mass_delete'];
		$module            = isset( $options['module'] ) && is_string( $options['module'] ) && '' !== trim( $options['module'] )
			? trim( $options['module'] )
			: null;

		$credentials = S3Credentials::fromConfig();

		if ( $credentials instanceof WP_Error ) {
			Logger::logWpError( $credentials );

			return $credentials;
		}

		// Cover one HTTP attempt, up to 10 seconds of built-in backoff and local overhead.
		$lease_seconds = max( $config->leaseSeconds, $credentials->requestTimeout + 15 );
		if ( $lease_seconds > $config->leaseSeconds ) {
			Logger::warning(
				'Raised lease_seconds for this run to cover the S3 timeout and retry delay.',
				[ 'lease_seconds' => $config->leaseSeconds, 'effective_lease_seconds' => $lease_seconds ]
			);
		}

		$delete_cap             = $allow_mass_delete ? 0 : $config->deleteCapPerRun;
		$deletes_paused         = false;
		$stopped_by_delete_cap  = false;
		$stopped_by_time_budget = false;
		$stopped_by_batch_limit = false;
		$stopped_by_circuit     = false;

		// Pre-flight check: if pending single-object deletes already exceed the
		// cap, park deletes and alert immediately, but keep draining PUTs so
		// ongoing backups across the network are never starved.
		if ( $delete_cap > 0 ) {
			$pending_deletes = QueueTable::countPendingDeletes( $module );

			if ( $pending_deletes > $delete_cap ) {
				self::tripDeleteCap(
					reason: 'pending_deletes_exceed_cap',
					delete_cap: $delete_cap,
					deleted_so_far: 0,
					attempted_deletes: $pending_deletes,
					item: null,
				);
				$deletes_paused        = true;
				$stopped_by_delete_cap = true;
			}
		}

		$deadline             = self::computeDeadline( $started, $raw_budget );
		$processed            = 0;
		$succeeded            = 0;
		$failed               = 0;
		$exhausted            = 0;
		$deleted_objects      = 0;
		$consecutive_failures = 0;
		$cursor_id            = 0;

		while ( true ) {
			if ( $batch_size > 0 && $processed >= $batch_size ) {
				$stopped_by_batch_limit = true;
				break;
			}

			if ( null !== $deadline && microtime( true ) >= $deadline ) {
				$stopped_by_time_budget = true;
				break;
			}

			$candidate = QueueTable::nextRunnable( $cursor_id, $module, $deletes_paused );

			if ( ! $candidate instanceof QueueItem ) {
				break;
			}

			$cursor_id = $candidate->id;
			$lease     = QueueTable::claim( $candidate->id, $lease_seconds );

			if ( null === $lease ) {
				continue;
			}

			$item = QueueTable::get( $candidate->id );

			if ( ! $item instanceof QueueItem ) {
				continue;
			}

			// A worker that died mid-item leaves an expired lease; once re-claims
			// pass max_attempts, fail the item so it cannot loop forever.
			if ( $item->attempts > $config->maxAttempts ) {
				$error = new WP_Error(
					'attempts_exhausted',
					'Backup queue item exceeded maximum retry attempts after interrupted runs.',
					[ 'item_id' => $item->id, 'attempts' => $item->attempts ]
				);
				self::exhaustItem( $item, $lease, $error );
				$processed++;
				$exhausted++;
				continue;
			}

			$client = new S3Client(
				$credentials,
				static fn (): bool => QueueTable::renewLease( $item->id, $lease, $lease_seconds ),
			);

			try {
				$outcome = match ( $item->operation ) {
					Operation::Put          => self::handlePut( $client, $item ),
					Operation::Delete       => self::handleDelete( $client, $item, $delete_cap, $deleted_objects ),
					Operation::DeletePrefix => self::handleDeletePrefix( $client, $item, $delete_cap, $deleted_objects, $deadline ),
				};
			} catch ( Throwable $e ) {
				$outcome = [
					'status'          => 'error',
					'error'           => new WP_Error( 'sender_exception', $e->getMessage(), [ 'item_id' => $item->id ] ),
					'permanent'       => false,
					'deleted_objects' => 0,
				];
			}

			if ( 'delete_cap' === $outcome['status'] ) {
				QueueTable::releaseWithoutPenalty( $item, $lease );

				if ( ! $deletes_paused ) {
					self::tripDeleteCap(
						reason: $outcome['reason'],
						delete_cap: $delete_cap,
						deleted_so_far: $deleted_objects,
						attempted_deletes: $outcome['attempted_deletes'],
						item: $item,
					);
				}

				// Park deletes for the rest of the run; keep draining PUTs!
				$deletes_paused        = true;
				$stopped_by_delete_cap = true;
				continue;
			}

			if ( 'paused_time_budget' === $outcome['status'] ) {
				$deleted_objects += $outcome['deleted_objects'];
				QueueTable::releaseWithoutPenalty( $item, $lease );
				$stopped_by_time_budget = true;
				break;
			}

			if ( 'error' === $outcome['status'] && 'lease_lost' === $outcome['error']->get_error_code() ) {
				$deleted_objects += $outcome['deleted_objects'];
				Logger::warning(
					sprintf( 'Lost worker lease while processing queue item #%d (%s).', $item->id, $item->s3Key ),
					[ 'item_id' => $item->id, 's3_key' => $item->s3Key ]
				);
				continue;
			}

			if ( 'ok' === $outcome['status'] ) {
				$consecutive_failures = 0;
				$send_result          = $outcome['result'];
				$deleted_objects     += $send_result->objectsDeleted;

				// Verify lease ownership before publishing confirmations so a
				// stalled worker that lost its lease cannot emit duplicate alerts
				// or overwrite newer metadata.
				if ( ! QueueTable::holdsLease( $item->id, $lease ) ) {
					// Avoid replaying a confirmed delete marker after a timeout. The
					// token check leaves a reclaimed row entirely to its new owner.
					if ( Operation::Put !== $item->operation && QueueTable::deleteWithLease( $item->id, $lease ) ) {
						$processed++;
						$succeeded++;
					}

					Logger::warning(
						sprintf( 'Skipping item_sent notification for item #%d because the worker lease could not be verified at completion.', $item->id ),
						[ 'item_id' => $item->id, 's3_key' => $item->s3Key ]
					);
					continue;
				}

				self::notifyItemSent( $item, $send_result );

				if ( ! QueueTable::deleteWithLease( $item->id, $lease ) ) {
					Logger::warning(
						sprintf( 'Queue item #%d was confirmed in S3 but its lease changed before row removal.', $item->id ),
						[ 'item_id' => $item->id, 's3_key' => $item->s3Key ]
					);
				}

				$processed++;
				$succeeded++;
				continue;
			}

			$deleted_objects += $outcome['deleted_objects'];
			$error            = $outcome['error'];
			$error_code       = (string) $error->get_error_code();

			// Systemic auth/bucket failures trip the circuit breaker immediately
			// without burning the item's retry budget.
			if ( in_array( $error_code, self::SYSTEMIC_ERROR_CODES, true ) ) {
				QueueTable::releaseWithoutPenalty( $item, $lease );
				self::tripCircuitBreaker( 'systemic_s3_error', $error, $item, $consecutive_failures + 1 );
				$stopped_by_circuit = true;
				break;
			}

			$processed++;

			if ( $outcome['permanent'] || $item->attempts >= $config->maxAttempts ) {
				self::exhaustItem( $item, $lease, $error );
				$exhausted++;
			} else {
				self::retryItem( $item, $lease, $error );
				$failed++;
			}

			if ( ! $outcome['permanent'] ) {
				$consecutive_failures++;

				if ( $config->circuitBreakerThreshold > 0 && $consecutive_failures >= $config->circuitBreakerThreshold ) {
					self::tripCircuitBreaker( 'consecutive_failures_threshold', $error, $item, $consecutive_failures );
					$stopped_by_circuit = true;
					break;
				}
			}
		}

		$run_result = new RunResult(
			processed: $processed,
			succeeded: $succeeded,
			failed: $failed,
			exhausted: $exhausted,
			deletedObjects: $deleted_objects,
			stoppedByDeleteCap: $stopped_by_delete_cap,
			stoppedByTimeBudget: $stopped_by_time_budget,
			stoppedByBatchLimit: $stopped_by_batch_limit,
			elapsedSeconds: microtime( true ) - $started,
			stoppedByCircuitBreaker: $stopped_by_circuit,
		);

		do_action( 'pv/ms-offsite-backups/run_completed', $run_result );

		return $run_result;
	}

	/**
	 * @return array{status: 'ok', result: SendResult}
	 *       | array{status: 'error', error: WP_Error, permanent: bool, deleted_objects: int}
	 */
	private static function handlePut( S3Client $client, QueueItem $item ): array {
		if ( ! Multisite::siteExists( $item->blogId ) ) {
			return [
				'status'          => 'error',
				'error'           => new WP_Error(
					'site_deleted',
					sprintf( 'Cannot upload file for site %d because the site no longer exists.', $item->blogId ),
					[ 'blog_id' => $item->blogId, 's3_key' => $item->s3Key ]
				),
				'permanent'       => true,
				'deleted_objects' => 0,
			];
		}

		$resolved = Multisite::withSite(
			$item->blogId,
			static function () use ( $item ): array|WP_Error {
				$local_path = PathResolver::resolveLocalFilePath( $item );

				if ( $local_path instanceof WP_Error ) {
					return $local_path;
				}

				$filetype     = wp_check_filetype( $item->relativePath );
				$default_mime = is_string( $filetype['type'] ) && '' !== $filetype['type']
					? $filetype['type']
					: 'application/octet-stream';
				$filtered     = apply_filters( 'pv/ms-offsite-backups/object_content_type', $default_mime, $item, $local_path );
				$content_type = is_string( $filtered ) && '' !== trim( $filtered ) ? trim( $filtered ) : $default_mime;

				return [
					'path'         => $local_path,
					'content_type' => $content_type,
				];
			}
		);

		if ( $resolved instanceof WP_Error ) {
			return [
				'status'          => 'error',
				'error'           => $resolved,
				'permanent'       => false,
				'deleted_objects' => 0,
			];
		}

		$extra_headers = [];
		$filtered_opts = apply_filters( 'pv/ms-offsite-backups/put_object_options', [ 'headers' => [] ], $item );

		if ( is_array( $filtered_opts ) && isset( $filtered_opts['headers'] ) && is_array( $filtered_opts['headers'] ) ) {
			foreach ( $filtered_opts['headers'] as $header_name => $header_value ) {
				if ( is_string( $header_name ) && is_string( $header_value ) ) {
					$extra_headers[ $header_name ] = $header_value;
				}
			}
		}

		$response = $client->putFile(
			key: $item->s3Key,
			local_path: $resolved['path'],
			content_type: $resolved['content_type'],
			extra_headers: $extra_headers,
		);

		if ( $response instanceof WP_Error ) {
			return [
				'status'          => 'error',
				'error'           => $response,
				'permanent'       => false,
				'deleted_objects' => 0,
			];
		}

		return [
			'status' => 'ok',
			'result' => new SendResult(
				operation: Operation::Put,
				s3Key: $item->s3Key,
				completedAt: time(),
				etag: $response->etag(),
				objectsDeleted: 0,
				versionId: $response->versionId(),
				sizeBytes: $response->sizeBytes,
				sha256: $response->sha256,
			),
		];
	}

	/**
	 * @return array{status: 'ok', result: SendResult}
	 *       | array{status: 'error', error: WP_Error, permanent: bool, deleted_objects: int}
	 *       | array{status: 'delete_cap', reason: string, attempted_deletes: int}
	 */
	private static function handleDelete( S3Client $client, QueueItem $item, int $delete_cap, int $deleted_so_far ): array {
		if ( $delete_cap > 0 && ( $deleted_so_far + 1 ) > $delete_cap ) {
			return [
				'status'            => 'delete_cap',
				'reason'            => 'run_deletes_exceed_cap',
				'attempted_deletes' => $deleted_so_far + 1,
			];
		}

		$response = $client->deleteObject( $item->s3Key );

		if ( $response instanceof WP_Error ) {
			return [
				'status'          => 'error',
				'error'           => $response,
				'permanent'       => false,
				'deleted_objects' => 0,
			];
		}

		return [
			'status' => 'ok',
			'result' => new SendResult(
				operation: Operation::Delete,
				s3Key: $item->s3Key,
				completedAt: time(),
				etag: '',
				objectsDeleted: 1,
			),
		];
	}

	/**
	 * Validates the prefix shape and confirms the site no longer exists before
	 * listing and deleting every key under `wp-content/uploads/sites/<blog_id>/`.
	 *
	 * @return array{status: 'ok', result: SendResult}
	 *       | array{status: 'error', error: WP_Error, permanent: bool, deleted_objects: int}
	 *       | array{status: 'delete_cap', reason: string, attempted_deletes: int}
	 *       | array{status: 'paused_time_budget', deleted_objects: int}
	 */
	private static function handleDeletePrefix(
		S3Client $client,
		QueueItem $item,
		int $delete_cap,
		int $deleted_so_far,
		?float $deadline,
	): array {
		$prefix_error = PathResolver::validateDeletePrefix( $item->s3Key, $item->blogId );

		if ( $prefix_error instanceof WP_Error ) {
			return [
				'status'          => 'error',
				'error'           => $prefix_error,
				'permanent'       => true,
				'deleted_objects' => 0,
			];
		}

		if ( Multisite::siteExists( $item->blogId ) ) {
			return [
				'status'          => 'error',
				'error'           => new WP_Error(
					'site_still_exists',
					sprintf( 'Refused prefix delete for site %d because the site still exists.', $item->blogId ),
					[ 'blog_id' => $item->blogId, 'prefix' => $item->s3Key ]
				),
				'permanent'       => true,
				'deleted_objects' => 0,
			];
		}

		// When a delete cap is active, preflight-list all keys first so we stop
		// BEFORE deleting anything if the prefix exceeds the remaining budget.
		if ( $delete_cap > 0 ) {
			$remaining = max( 0, $delete_cap - $deleted_so_far );
			$keys      = [];
			$token     = null;

			while ( true ) {
				if ( null !== $deadline && microtime( true ) >= $deadline ) {
					return [
						'status'          => 'paused_time_budget',
						'deleted_objects' => 0,
					];
				}

				$max_keys = min( 1000, max( 1, ( $remaining + 1 ) - count( $keys ) ) );
				$page     = $client->listObjectsV2( $item->s3Key, $token, $max_keys );

				if ( $page instanceof WP_Error ) {
					return [
						'status'          => 'error',
						'error'           => $page,
						'permanent'       => false,
						'deleted_objects' => 0,
					];
				}

				foreach ( $page['keys'] as $key ) {
					if ( str_starts_with( $key, $item->s3Key ) ) {
						$keys[] = $key;
					}
				}

				if ( count( $keys ) > $remaining ) {
					return [
						'status'            => 'delete_cap',
						'reason'            => 'prefix_deletes_exceed_cap',
						'attempted_deletes' => $deleted_so_far + count( $keys ),
					];
				}

				if ( ! $page['is_truncated'] ) {
					break;
				}

				if ( null === $page['next_continuation_token'] ) {
					return [
						'status'          => 'error',
						'error'           => new WP_Error(
							's3_truncated_without_token',
							sprintf( 'S3 ListObjectsV2 returned IsTruncated=true without NextContinuationToken for %s.', $item->s3Key )
						),
						'permanent'       => false,
						'deleted_objects' => 0,
					];
				}

				$token = $page['next_continuation_token'];
			}

			$deleted_count = 0;

			if ( [] !== $keys ) {
				if ( null !== $deadline && microtime( true ) >= $deadline ) {
					return [
						'status'          => 'paused_time_budget',
						'deleted_objects' => 0,
					];
				}

				$batch_result = $client->deleteObjects( $keys );

				if ( $batch_result instanceof WP_Error ) {
					$partial_deleted = self::extractDeletedCount( $batch_result );

					return [
						'status'          => 'error',
						'error'           => $batch_result,
						'permanent'       => false,
						'deleted_objects' => $partial_deleted,
					];
				}

				$deleted_count = $batch_result['deleted'];

				if ( [] !== $batch_result['errors'] ) {
					return [
						'status'          => 'error',
						'error'           => new WP_Error(
							's3_batch_delete_partial_failure',
							sprintf( 'S3 batch delete failed for %d key(s) under %s.', count( $batch_result['errors'] ), $item->s3Key ),
							[ 'errors' => array_slice( $batch_result['errors'], 0, 10 ) ]
						),
						'permanent'       => false,
						'deleted_objects' => $deleted_count,
					];
				}
			}

			return [
				'status' => 'ok',
				'result' => new SendResult(
					operation: Operation::DeletePrefix,
					s3Key: $item->s3Key,
					completedAt: time(),
					etag: '',
					objectsDeleted: $deleted_count,
				),
			];
		}

		// Mass-delete override (or delete_cap = 0): stream pages, renew lease,
		// check deadline before every list and delete request, and pause cleanly.
		$deleted_count = 0;
		$token         = null;

		while ( true ) {
			if ( null !== $deadline && microtime( true ) >= $deadline ) {
				return [
					'status'          => 'paused_time_budget',
					'deleted_objects' => $deleted_count,
				];
			}

			$page = $client->listObjectsV2( $item->s3Key, $token, 1000 );

			if ( $page instanceof WP_Error ) {
				return [
					'status'          => 'error',
					'error'           => $page,
					'permanent'       => false,
					'deleted_objects' => $deleted_count,
				];
			}

			$page_keys = array_values(
				array_filter(
					$page['keys'],
					static fn ( string $key ): bool => str_starts_with( $key, $item->s3Key )
				)
			);

			if ( [] !== $page_keys ) {
				if ( null !== $deadline && microtime( true ) >= $deadline ) {
					return [
						'status'          => 'paused_time_budget',
						'deleted_objects' => $deleted_count,
					];
				}

				$batch_result = $client->deleteObjects( $page_keys );

				if ( $batch_result instanceof WP_Error ) {
					return [
						'status'          => 'error',
						'error'           => $batch_result,
						'permanent'       => false,
						'deleted_objects' => $deleted_count + self::extractDeletedCount( $batch_result ),
					];
				}

				$deleted_count += $batch_result['deleted'];

				if ( [] !== $batch_result['errors'] ) {
					return [
						'status'          => 'error',
						'error'           => new WP_Error(
							's3_batch_delete_partial_failure',
							sprintf( 'S3 batch delete failed for %d key(s) under %s.', count( $batch_result['errors'] ), $item->s3Key ),
							[ 'errors' => array_slice( $batch_result['errors'], 0, 10 ) ]
						),
						'permanent'       => false,
						'deleted_objects' => $deleted_count,
					];
				}
			}

			if ( ! $page['is_truncated'] ) {
				break;
			}

			if ( null === $page['next_continuation_token'] ) {
				return [
					'status'          => 'error',
					'error'           => new WP_Error(
						's3_truncated_without_token',
						sprintf( 'S3 ListObjectsV2 returned IsTruncated=true without NextContinuationToken for %s.', $item->s3Key )
					),
					'permanent'       => false,
					'deleted_objects' => $deleted_count,
				];
			}

			$token = $page['next_continuation_token'];
		}

		return [
			'status' => 'ok',
			'result' => new SendResult(
				operation: Operation::DeletePrefix,
				s3Key: $item->s3Key,
				completedAt: time(),
				etag: '',
				objectsDeleted: $deleted_count,
			),
		];
	}

	/**
	 * Fires module-specific confirmation and global notification independently
	 * so an exception in a global observer cannot prevent the owning module from
	 * recording confirmation state.
	 */
	private static function notifyItemSent( QueueItem $item, SendResult $result ): void {
		$module_hook = 'pv/ms-offsite-backups/item_sent/' . $item->module;

		try {
			do_action( "pv/ms-offsite-backups/item_sent/{$item->module}", $item, $result );
		} catch ( Throwable $e ) {
			Logger::error(
				sprintf( 'A %s listener threw an exception after S3 confirmed the operation.', $module_hook ),
				[
					'hook'      => $module_hook,
					'item_id'   => $item->id,
					'module'    => $item->module,
					's3_key'    => $item->s3Key,
					'exception' => $e->getMessage(),
				]
			);
		}

		// A module listener may block long enough for another worker to claim the row.
		if ( ! QueueTable::holdsLease( $item->id, $item->leaseToken ) ) {
			Logger::warning( 'Skipping global item_sent after lease loss in a module listener.', [ 'item_id' => $item->id ] );
			return;
		}

		try {
			do_action( 'pv/ms-offsite-backups/item_sent', $item, $result );
		} catch ( Throwable $e ) {
			Logger::error(
				'A pv/ms-offsite-backups/item_sent listener threw an exception after S3 confirmed the operation.',
				[
					'hook'      => 'pv/ms-offsite-backups/item_sent',
					'item_id'   => $item->id,
					'module'    => $item->module,
					's3_key'    => $item->s3Key,
					'exception' => $e->getMessage(),
				]
			);
		}
	}

	private static function retryItem( QueueItem $item, string $lease, WP_Error $error ): void {
		$code    = (string) $error->get_error_code();
		$message = $error->get_error_message();

		QueueTable::releaseForRetry( $item, $lease, $code, $message );
		Logger::logWpError( $error, LogLevel::Warning );

		$updated = QueueTable::get( $item->id ) ?? $item;
		do_action( 'pv/ms-offsite-backups/item_failed', $updated, $error );
	}

	private static function exhaustItem( QueueItem $item, string $lease, WP_Error $error ): void {
		$code    = (string) $error->get_error_code();
		$message = $error->get_error_message();

		QueueTable::markFailed( $item->id, $lease, $code, $message );
		Logger::error(
			sprintf( 'Backup queue item #%d (%s %s) failed permanently after %d attempt(s): %s', $item->id, $item->operation->value, $item->s3Key, $item->attempts, $message ),
			[
				'item'       => $item->toArray(),
				'error_code' => $code,
				'error_data' => $error->get_error_data(),
			]
		);

		$updated = QueueTable::get( $item->id ) ?? $item;
		do_action( 'pv/ms-offsite-backups/item_exhausted', $updated, $error );
	}

	private static function tripDeleteCap(
		string $reason,
		int $delete_cap,
		int $deleted_so_far,
		int $attempted_deletes,
		?QueueItem $item,
	): void {
		$context = [
			'reason'            => $reason,
			'delete_cap'        => $delete_cap,
			'deleted_so_far'    => $deleted_so_far,
			'attempted_deletes' => $attempted_deletes,
			'item'              => $item?->toArray(),
		];

		Logger::critical(
			sprintf( 'Offsite backup deletes paused: delete safety cap (%d) exceeded (%s; attempted %d). PUT backups continue.', $delete_cap, $reason, $attempted_deletes ),
			$context
		);

		do_action( 'pv/ms-offsite-backups/delete_cap_exceeded', $context, $item );
	}

	private static function tripCircuitBreaker(
		string $reason,
		WP_Error $error,
		QueueItem $item,
		int $consecutive_failures,
	): void {
		$context = [
			'reason'               => $reason,
			'error_code'           => (string) $error->get_error_code(),
			'error_message'        => $error->get_error_message(),
			'consecutive_failures' => $consecutive_failures,
			'item'                 => $item->toArray(),
		];

		Logger::critical(
			sprintf( 'Offsite backup run stopped by circuit breaker (%s): %s', $reason, $error->get_error_message() ),
			$context
		);

		do_action( 'pv/ms-offsite-backups/circuit_opened', $context, $error, $item );
	}

	private static function extractDeletedCount( WP_Error $error ): int {
		$data = $error->get_error_data();

		return is_array( $data ) && isset( $data['deleted'] ) && is_int( $data['deleted'] )
			? max( 0, $data['deleted'] )
			: 0;
	}

	private static function computeDeadline( float $started, float $budget_seconds ): ?float {
		if ( $budget_seconds <= 0.0 ) {
			return null;
		}

		$effective = $budget_seconds;
		$is_cli    = defined( 'WP_CLI' ) && WP_CLI;

		if ( ! $is_cli ) {
			$max_exec = (int) ini_get( 'max_execution_time' );
			if ( $max_exec > 0 ) {
				$effective = min( $effective, max( 5.0, $max_exec * 0.7 ) );
			}
		}

		return $started + $effective;
	}
}

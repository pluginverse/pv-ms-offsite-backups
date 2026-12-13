<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Tests;

use PV\MsOffsiteBackups\Config;
use PV\MsOffsiteBackups\Multisite;
use PV\MsOffsiteBackups\Queue\Operation;
use PV\MsOffsiteBackups\Queue\QueueApi;
use PV\MsOffsiteBackups\Queue\QueueItem;
use PV\MsOffsiteBackups\Queue\QueueStatus;
use PV\MsOffsiteBackups\Queue\QueueTable;
use PV\MsOffsiteBackups\S3\S3Request;
use PV\MsOffsiteBackups\S3\S3Response;
use PV\MsOffsiteBackups\Schema;
use PV\MsOffsiteBackups\Sender\RunResult;
use PV\MsOffsiteBackups\Sender\Sender;
use PV\MsOffsiteBackups\Sender\SendResult;
use WP_Error;
use WP_UnitTestCase;

final class SenderTest extends WP_UnitTestCase {

	/** @var list<string> */
	private array $createdFiles = [];

	/** @var list<S3Request> */
	private array $s3Requests = [];

	/** @var list<int> */
	private array $exhaustedIds = [];

	public function set_up(): void {
		parent::set_up();

		Config::reset();
		Schema::createTables();
		$this->truncateQueue();
		$this->createdFiles = [];
		$this->s3Requests   = [];
		$this->exhaustedIds = [];

		add_filter( 'pv/ms-offsite-backups/s3_retry_delay_ms', static fn (): int => 0 );
		add_filter(
			'pv/ms-offsite-backups/s3_credentials',
			static fn ( array $creds ): array => [
				'bucket'            => 'network-media-backups',
				'region'            => 'us-east-1',
				'access_key_id'     => 'AKIAEXAMPLE',
				'secret_access_key' => 'SECRETEXAMPLE',
				'http_max_retries'  => 0,
			] + $creds
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'pv/ms-offsite-backups/config' );
		remove_all_filters( 'pv/ms-offsite-backups/s3_credentials' );
		remove_all_filters( 'pv/ms-offsite-backups/s3_pre_http_request' );
		remove_all_filters( 'pv/ms-offsite-backups/s3_retry_delay_ms' );
		remove_all_actions( 'pv/ms-offsite-backups/item_sent' );
		remove_all_actions( 'pv/ms-offsite-backups/item_sent/custom_module' );
		remove_all_actions( 'pv/ms-offsite-backups/item_exhausted' );
		remove_all_actions( 'pv/ms-offsite-backups/delete_cap_exceeded' );

		add_filter( 'pv/ms-offsite-backups/config', [ Config::class, 'defaults' ], 0 );
		Config::reset();
		$this->truncateQueue();

		foreach ( $this->createdFiles as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}

		parent::tear_down();
	}

	public function test_retries_failed_item_across_runs_without_blocking_others_and_exhausts_at_five(): void {
		$subsite_id = self::factory()->blog->create();

		$bad_rel  = '2026/12/flaky.jpg';
		$good_rel = '2026/12/healthy.jpg';
		$this->writeSiteUpload( $subsite_id, $bad_rel, 'flaky-bytes' );
		$this->writeSiteUpload( $subsite_id, $good_rel, 'healthy-bytes' );

		$bad_id  = QueueApi::enqueueItem( $subsite_id, $bad_rel, 'custom_module', 'bad-1' );
		$good_id = QueueApi::enqueueItem( $subsite_id, $good_rel, 'custom_module', 'good-1' );
		self::assertIsInt( $bad_id );
		self::assertIsInt( $good_id );

		$sent_refs = [];

		add_action(
			'pv/ms-offsite-backups/item_sent/custom_module',
			static function ( QueueItem $item, SendResult $result ) use ( &$sent_refs ): void {
				$sent_refs[] = [ $item->objectRef, $result->etag ];
			},
			10,
			2
		);

		add_action(
			'pv/ms-offsite-backups/item_exhausted',
			function ( QueueItem $item ): void {
				$this->exhaustedIds[] = $item->id;
			}
		);

		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ): S3Response {
				unset( $pre );
				$this->s3Requests[] = $request;

				if ( str_contains( $request->url, 'flaky.jpg' ) ) {
					return new S3Response( 500, [], '<Error><Code>InternalError</Code><Message>Boom</Message></Error>' );
				}

				return new S3Response( 200, [ 'etag' => '"good-etag"' ], '' );
			},
			10,
			2
		);

		// Run 1: flaky fails (attempt 1, stays queued for next run), healthy succeeds and is removed!
		$run1 = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run1 );
		self::assertSame( 2, $run1->processed );
		self::assertSame( 1, $run1->succeeded );
		self::assertSame( 1, $run1->failed );
		self::assertSame( 0, $run1->exhausted );
		self::assertNull( QueueTable::get( $good_id ) );
		self::assertSame( [ [ 'good-1', 'good-etag' ] ], $sent_refs );

		$after_run1 = QueueTable::get( $bad_id );
		self::assertInstanceOf( QueueItem::class, $after_run1 );
		self::assertSame( QueueStatus::Queued, $after_run1->status );
		self::assertSame( 1, $after_run1->attempts );

		// Runs 2, 3, 4: still retries and stays queued.
		for ( $attempt = 2; $attempt <= 4; $attempt++ ) {
			$run = Sender::processQueue();
			self::assertInstanceOf( RunResult::class, $run );
			self::assertSame( 1, $run->failed );
			self::assertSame( 0, $run->exhausted );
			self::assertSame( [], $this->exhaustedIds() );
		}

		// Run 5: hits max_attempts (5), marks failed, fires item_exhausted.
		$run5 = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run5 );
		self::assertSame( 0, $run5->failed );
		self::assertSame( 1, $run5->exhausted );
		self::assertSame( [ $bad_id ], $this->exhaustedIds() );

		$exhausted_item = QueueTable::get( $bad_id );
		self::assertInstanceOf( QueueItem::class, $exhausted_item );
		self::assertSame( QueueStatus::Failed, $exhausted_item->status );
		self::assertSame( 5, $exhausted_item->attempts );

		// Run 6: does NOT retry exhausted item until requeued.
		$run6 = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run6 );
		self::assertSame( 0, $run6->processed );
	}

	public function test_delete_cap_stops_preflight_when_pending_deletes_exceed_limit(): void {
		$subsite_id = self::factory()->blog->create();

		add_filter(
			'pv/ms-offsite-backups/config',
			static fn ( array $config ): array => [ 'delete_cap_per_run' => 3 ] + $config
		);
		Config::reset();

		for ( $i = 1; $i <= 4; $i++ ) {
			QueueApi::enqueueItem( $subsite_id, "2026/12/file-{$i}.jpg", 'native_media', (string) $i, Operation::Delete );
		}

		$alerts = [];
		add_action(
			'pv/ms-offsite-backups/delete_cap_exceeded',
			static function ( array $context ) use ( &$alerts ): void {
				$alerts[] = $context;
			}
		);

		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ): S3Response {
				unset( $pre );
				$this->s3Requests[] = $request;

				return new S3Response( 204, [], '' );
			},
			10,
			2
		);

		// Default run stops BEFORE issuing any S3 DELETE calls.
		$stopped = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $stopped );
		self::assertTrue( $stopped->stoppedByDeleteCap );
		self::assertSame( 0, $stopped->deletedObjects );
		self::assertSame( 0, $this->s3RequestCount() );
		self::assertCount( 1, $alerts );
		self::assertSame( 'pending_deletes_exceed_cap', $alerts[0]['reason'] );

		// Explicit CLI override (`allow_mass_delete => true`) deletes all 4 items.
		$override = Sender::processQueue( [ 'allow_mass_delete' => true ] );
		self::assertInstanceOf( RunResult::class, $override );
		self::assertFalse( $override->stoppedByDeleteCap );
		self::assertSame( 4, $override->succeeded );
		self::assertSame( 4, $override->deletedObjects );
		self::assertSame( 4, $this->s3RequestCount() );
	}

	public function test_delete_prefix_stops_when_keys_exceed_cap_and_succeeds_with_override(): void {
		$subsite_id = self::factory()->blog->create();

		// Delete the site so it no longer exists (and queues delete_prefix automatically).
		$deleted = wp_delete_site( $subsite_id );
		self::assertNotWPError( $deleted );

		add_filter(
			'pv/ms-offsite-backups/config',
			static fn ( array $config ): array => [ 'delete_cap_per_run' => 2 ] + $config
		);
		Config::reset();

		$prefix = sprintf( 'wp-content/uploads/sites/%d/', $subsite_id );
		$alerts = [];

		add_action(
			'pv/ms-offsite-backups/delete_cap_exceeded',
			static function ( array $context ) use ( &$alerts ): void {
				$alerts[] = $context;
			}
		);

		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ) use ( $prefix ): S3Response {
				unset( $pre );
				$this->s3Requests[] = $request;

				if ( 'GET' === $request->method ) {
					return new S3Response(
						200,
						[],
						sprintf(
							'<?xml version="1.0" encoding="UTF-8"?>
							<ListBucketResult>
								<IsTruncated>false</IsTruncated>
								<Contents><Key>%sa.jpg</Key></Contents>
								<Contents><Key>%sb.jpg</Key></Contents>
								<Contents><Key>%sc.jpg</Key></Contents>
							</ListBucketResult>',
							$prefix,
							$prefix,
							$prefix
						)
					);
				}

				return new S3Response( 200, [], '<DeleteResult></DeleteResult>' );
			},
			10,
			2
		);

		// 3 keys > cap of 2 -> stops before calling POST ?delete=, releases item without penalty.
		$blocked = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $blocked );
		self::assertTrue( $blocked->stoppedByDeleteCap );
		self::assertSame( 0, $blocked->deletedObjects );
		self::assertCount( 1, $this->s3Requests ); // Only GET list, zero POST delete.
		self::assertCount( 1, $alerts );

		$pending = QueueTable::nextRunnable();
		self::assertInstanceOf( QueueItem::class, $pending );
		self::assertSame( 0, $pending->attempts );

		// With allow_mass_delete => true, all 3 keys are batch-deleted and queue row removed.
		$override = Sender::processQueue( [ 'allow_mass_delete' => true ] );
		self::assertInstanceOf( RunResult::class, $override );
		self::assertFalse( $override->stoppedByDeleteCap );
		self::assertSame( 1, $override->succeeded );
		self::assertSame( 3, $override->deletedObjects );
		self::assertNull( QueueTable::nextRunnable() );
	}

	public function test_delete_prefix_refuses_live_site_and_tampered_prefix(): void {
		$live_site_id = self::factory()->blog->create();

		$live_item_id = QueueApi::enqueueDeletePrefix( $live_site_id );
		self::assertIsInt( $live_item_id );

		// Also inject a tampered row directly in SQL to verify sender re-validates prefix shape.
		$wpdb = Schema::db();
		$wpdb->insert(
			Schema::queueTable(),
			[
				'blog_id'            => 999999,
				'operation'          => Operation::DeletePrefix->value,
				'module'             => 'site_cleanup',
				'object_ref'         => 'tampered',
				'relative_path'      => 'wp-content/uploads/',
				's3_key'             => 'wp-content/uploads/',
				'status'             => QueueStatus::Queued->value,
				'attempts'           => 0,
				'last_error_code'    => '',
				'last_error_message' => '',
				'lease_token'        => '',
				'lease_until_gmt'    => null,
				'created_gmt'        => QueueTable::now(),
				'updated_gmt'        => QueueTable::now(),
			]
		);
		$tampered_id = (int) $wpdb->insert_id;

		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ): S3Response {
				unset( $pre );
				$this->s3Requests[] = $request;

				return new S3Response( 200, [], '' );
			},
			10,
			2
		);

		$result = Sender::processQueue( [ 'allow_mass_delete' => true ] );
		self::assertInstanceOf( RunResult::class, $result );
		self::assertSame( 2, $result->exhausted );
		self::assertCount( 0, $this->s3Requests ); // Zero S3 calls!

		$live_item     = QueueTable::get( $live_item_id );
		$tampered_item = QueueTable::get( $tampered_id );

		self::assertInstanceOf( QueueItem::class, $live_item );
		self::assertSame( QueueStatus::Failed, $live_item->status );
		self::assertSame( 'site_still_exists', $live_item->lastErrorCode );

		self::assertInstanceOf( QueueItem::class, $tampered_item );
		self::assertSame( QueueStatus::Failed, $tampered_item->status );
		self::assertSame( 'invalid_delete_prefix', $tampered_item->lastErrorCode );
	}

	public function test_batch_size_limits_items_per_run(): void {
		$subsite_id = self::factory()->blog->create();

		for ( $i = 1; $i <= 3; $i++ ) {
			$rel = "2026/12/batch-{$i}.txt";
			$this->writeSiteUpload( $subsite_id, $rel, "content-{$i}" );
			QueueApi::enqueueItem( $subsite_id, $rel, 'custom_module', (string) $i );
		}

		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			static fn (): S3Response => new S3Response( 200, [ 'etag' => '"ok"' ], '' )
		);

		$run = apply_filters( 'pv/ms-offsite-backups/process_queue', null, [ 'batch_size' => 2 ] );
		self::assertInstanceOf( RunResult::class, $run );
		self::assertSame( 2, $run->processed );
		self::assertSame( 2, $run->succeeded );
		self::assertTrue( $run->stoppedByBatchLimit );
		self::assertSame( 1, QueueTable::stats()->queued );
	}

	public function test_misconfigured_credentials_leave_queue_untouched(): void {
		remove_all_filters( 'pv/ms-offsite-backups/s3_credentials' );

		$subsite_id = self::factory()->blog->create();

		$item_id = QueueApi::enqueueItem( $subsite_id, '2026/12/waiting.jpg', 'native_media', '1' );
		self::assertIsInt( $item_id );

		$result = Sender::processQueue();
		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 's3_misconfigured', $result->get_error_code() );

		$item = QueueTable::get( $item_id );
		self::assertInstanceOf( QueueItem::class, $item );
		self::assertSame( QueueStatus::Queued, $item->status );
		self::assertSame( 0, $item->attempts );
	}

	public function test_delete_cap_parks_deletes_without_blocking_put_backups(): void {
		$subsite_id = self::factory()->blog->create();
		$put_rel    = '2026/12/important-new-upload.jpg';
		$this->writeSiteUpload( $subsite_id, $put_rel, 'fresh-bytes' );

		add_filter(
			'pv/ms-offsite-backups/config',
			static fn ( array $config ): array => [ 'delete_cap_per_run' => 2 ] + $config
		);
		Config::reset();

		// Queue 3 deletes (exceeding cap of 2) BEFORE a PUT item.
		for ( $i = 1; $i <= 3; $i++ ) {
			QueueApi::enqueueItem( $subsite_id, "2026/12/del-{$i}.jpg", 'native_media', (string) $i, Operation::Delete );
		}
		$put_id = QueueApi::enqueueItem( $subsite_id, $put_rel, 'custom_module', 'put-after-cap', Operation::Put );
		self::assertIsInt( $put_id );

		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ): S3Response {
				unset( $pre );
				$this->s3Requests[] = $request;

				return new S3Response( 200, [ 'etag' => '"put-ok"' ], '' );
			},
			10,
			2
		);

		$run = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run );
		self::assertTrue( $run->stoppedByDeleteCap );
		self::assertSame( 0, $run->deletedObjects );
		self::assertSame( 1, $run->succeeded );
		self::assertNull( QueueTable::get( $put_id ) ); // PUT succeeded!
		self::assertSame( 3, QueueTable::stats()->queued ); // All 3 deletes stayed parked!
		self::assertSame( 1, $this->s3RequestCount() );
	}

	public function test_global_item_sent_exception_does_not_suppress_module_confirmation(): void {
		$subsite_id = self::factory()->blog->create();
		$rel        = '2026/12/isolated.jpg';
		$this->writeSiteUpload( $subsite_id, $rel, 'bytes' );
		$item_id = QueueApi::enqueueItem( $subsite_id, $rel, 'custom_module', 'iso-1' );
		self::assertIsInt( $item_id );

		$module_confirmed = false;
		add_action(
			'pv/ms-offsite-backups/item_sent',
			static function (): never {
				throw new \RuntimeException( 'Broken global observer' );
			}
		);
		add_action(
			'pv/ms-offsite-backups/item_sent/custom_module',
			static function () use ( &$module_confirmed ): void {
				$module_confirmed = true;
			}
		);
		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			static fn (): S3Response => new S3Response( 200, [ 'etag' => '"ok"' ], '' )
		);

		$run = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run );
		self::assertSame( 1, $run->succeeded );
		self::assertTrue( $module_confirmed );
		self::assertNull( QueueTable::get( $item_id ) );
	}

	public function test_systemic_s3_error_trips_circuit_breaker_without_burning_attempts(): void {
		$subsite_id = self::factory()->blog->create();
		$rel        = '2026/12/circuit.jpg';
		$this->writeSiteUpload( $subsite_id, $rel, 'bytes' );
		$item_id = QueueApi::enqueueItem( $subsite_id, $rel, 'custom_module', 'cb-1' );
		self::assertIsInt( $item_id );

		$circuit_fired = false;
		add_action(
			'pv/ms-offsite-backups/circuit_opened',
			static function () use ( &$circuit_fired ): void {
				$circuit_fired = true;
			}
		);
		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			static fn (): S3Response => new S3Response(
				400,
				[],
				'<Error><Code>ExpiredToken</Code><Message>The provided token has expired.</Message></Error>'
			)
		);

		try {
			$run = Sender::processQueue();
			self::assertInstanceOf( RunResult::class, $run );
			self::assertTrue( $run->stoppedByCircuitBreaker );
			self::assertTrue( $circuit_fired );

			$item = QueueTable::get( $item_id );
			self::assertInstanceOf( QueueItem::class, $item );
			self::assertSame( QueueStatus::Queued, $item->status );
			self::assertSame( 0, $item->attempts );
		} finally {
			remove_all_actions( 'pv/ms-offsite-backups/circuit_opened' );
		}
	}

	/**
	 * @return list<int>
	 */
	private function exhaustedIds(): array {
		return $this->exhaustedIds;
	}

	private function s3RequestCount(): int {
		return count( $this->s3Requests );
	}

	private function writeSiteUpload( int $blog_id, string $relative_path, string $contents ): string {
		return Multisite::withSite(
			$blog_id,
			function () use ( $relative_path, $contents ): string {
				$basedir = rtrim( wp_get_upload_dir()['basedir'], '/\\' );
				$full    = $basedir . '/' . ltrim( $relative_path, '/' );
				wp_mkdir_p( dirname( $full ) );
				file_put_contents( $full, $contents );
				$this->createdFiles[] = $full;

				return $full;
			}
		);
	}

	private function truncateQueue(): void {
		$wpdb = Schema::db();
		$sql  = $wpdb->prepare( 'DELETE FROM %i', Schema::queueTable() );
		if ( null !== $sql ) {
			$wpdb->query( $sql );
		}
	}
}

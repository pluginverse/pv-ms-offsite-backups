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

	public function test_put_receipts_and_delete_defaults_reach_both_existing_hooks(): void {
		$site = get_current_blog_id();
		$payloads = [ 'short' => "x\0y", 'empty' => '' ];
		foreach ( $payloads as $ref => $bytes ) {
			$this->writeSiteUpload( $site, "{$ref}.bin", $bytes );
			QueueApi::enqueueItem( $site, "{$ref}.bin", 'custom_module', $ref );
		}
		QueueApi::enqueueItem( $site, 'gone.bin', 'custom_module', 'gone', Operation::Delete );
		$events = [];
		foreach ( [ 'item_sent/custom_module', 'item_sent' ] as $hook ) {
			add_action(
				'pv/ms-offsite-backups/' . $hook,
				static function ( QueueItem $item, SendResult $result ) use ( &$events, $hook ): void {
					$events[ $hook ][ $item->objectRef ] = $result;
				},
				10,
				2
			);
		}
		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ): S3Response {
				unset( $pre );
				$this->s3Requests[] = $request;
				if ( 'DELETE' === $request->method ) {
					return new S3Response( 204, [ 'x-amz-version-id' => 'marker-version' ], '' );
				}

				$headers = '' === $request->body ? [] : [ 'X-Amz-Version-ID' => 'v1' ];

				return new S3Response( 200, $headers + [ 'ETag' => '"unchanged"' ], '' );
			},
			10,
			2
		);

		$run = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run );
		self::assertSame( 3, $run->succeeded );
		self::assertSame( [ 'PUT', 'PUT', 'DELETE' ], array_column( $this->s3Requests, 'method' ) );
		self::assertStringNotContainsString( 'versionId', $this->s3Requests[2]->url );
		self::assertSame( $events['item_sent/custom_module'], $events['item_sent'] );
		foreach ( $payloads as $ref => $bytes ) {
			$receipt = $events['item_sent'][ $ref ];
			self::assertSame( 'unchanged', $receipt->etag );
			self::assertSame( '' === $bytes ? null : 'v1', $receipt->versionId );
			self::assertSame( strlen( $bytes ), $receipt->sizeBytes );
			self::assertSame( hash( 'sha256', $bytes ), $receipt->sha256 );
			self::assertSame( $receipt->versionId, $receipt->toArray()['version_id'] );
			self::assertSame( $receipt->sizeBytes, $receipt->toArray()['size_bytes'] );
			self::assertSame( $receipt->sha256, $receipt->toArray()['sha256'] );
		}

		$delete = $events['item_sent']['gone'];
		$legacy = new SendResult( Operation::Delete, $delete->s3Key, $delete->completedAt, '', 1 );
		self::assertSame( $legacy->toArray(), $delete->toArray() );
		self::assertNull( $delete->versionId );
		self::assertNull( $delete->sizeBytes );
		self::assertNull( $delete->sha256 );
	}

	/** @return array<string, array{Operation, bool, list<string>}> */
	public static function slowOperations(): array {
		return [
			'single PUT' => [ Operation::Put, false, [ 'PUT' ] ],
			'multipart'  => [ Operation::Put, true, [ 'POST', 'PUT', 'PUT', 'POST' ] ],
			'delete'     => [ Operation::Delete, false, [ 'DELETE' ] ],
			'prefix'     => [ Operation::DeletePrefix, false, [ 'GET', 'POST' ] ],
		];
	}

	/**
	 * @dataProvider slowOperations
	 * @param list<string> $methods
	 */
	public function test_renewal_covers_every_attempt_even_when_retries_outlast_initial_lease( Operation $operation, bool $multipart, array $methods ): void {
		$site = get_current_blog_id();
		$body = $multipart ? str_repeat( 'x', Config::MIN_MULTIPART_BYTES ) . 'tail' : 'short';
		if ( Operation::Put === $operation ) {
			$this->writeSiteUpload( $site, 'slow.bin', $body );
		}
		$id = Operation::DeletePrefix === $operation
			? QueueApi::enqueueDeletePrefix( 987654 )
			: QueueApi::enqueueItem( $site, 'slow.bin', 'custom_module', '', $operation );
		self::assertIsInt( $id );
		$events = [];
		add_action( 'pv/ms-offsite-backups/item_sent', static function ( QueueItem $item, SendResult $result ) use ( &$events ): void {
			$events[] = $result;
		}, 10, 2 );
		add_filter( 'pv/ms-offsite-backups/s3_credentials', static fn ( array $creds ): array => [ 'http_max_retries' => 2 ] + $creds, 20 );
		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request, int $attempt ) use ( $id ): S3Response {
				$this->s3Requests[] = $request;
				// Simulate 120s + 120s + 70s per operation without a real wait.
				self::elapseLeaseTime( $id, $attempt < 3 ? 120 : 70 );
				if ( $attempt < 3 ) {
					return new S3Response( 503, [], '' );
				}
				$xml = match ( true ) {
					str_contains( $request->url, 'uploads=' ) => '<InitiateMultipartUploadResult><UploadId>id</UploadId></InitiateMultipartUploadResult>',
					'GET' === $request->method => '<ListBucketResult><IsTruncated>false</IsTruncated><Contents><Key>wp-content/uploads/sites/987654/a.jpg</Key></Contents></ListBucketResult>',
					str_contains( $request->url, 'delete=' ) => '<DeleteResult/>',
					'POST' === $request->method => '<CompleteMultipartUploadResult><ETag>final</ETag></CompleteMultipartUploadResult>',
					default => '',
				};
				return new S3Response( 200, [ 'etag' => 'ok' ], $xml );
			},
			10,
			3
		);

		$run = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run );
		self::assertSame( 1, $run->succeeded );
		self::assertNull( QueueTable::get( $id ) );
		self::assertCount( 1, $events );
		self::assertSame( Operation::Put === $operation ? hash( 'sha256', $body ) : null, $events[0]->sha256 );
		$attempts = array_map( static fn ( string $method ): array => [ $method, $method, $method ], $methods );
		self::assertSame( $attempts, array_chunk( array_column( $this->s3Requests, 'method' ), 3 ) );
	}

	public function test_worker_extends_short_lease_for_filtered_timeout_and_warns(): void {
		$id = QueueApi::enqueueItem( get_current_blog_id(), 'slow.jpg', 'custom_module', '', Operation::Delete );
		self::assertIsInt( $id );
		add_filter( 'pv/ms-offsite-backups/config', static fn ( array $config ): array => [ 'lease_seconds' => 30, 'log_level' => 4 ] + $config );
		Config::reset();
		add_filter( 'pv/ms-offsite-backups/s3_credentials', static fn ( array $creds ): array => [ 'request_timeout' => 400 ] + $creds, 20 );
		$warnings = [];
		add_action( 'pv/ms-offsite-backups/log', static function ( string $level, string $message, array $context ) use ( &$warnings ): void {
			$warnings[] = [ $level, $context ];
		}, 10, 3 );
		$until = null;
		add_filter( 'pv/ms-offsite-backups/s3_pre_http_request', static function () use ( $id, &$until ): S3Response {
			$until = QueueTable::get( $id )?->leaseUntilGmt;
			return new S3Response( 204, [], '' );
		} );
		$minimum = QueueTable::now( 415 );
		$run = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run );
		self::assertSame( 1, $run->succeeded );
		self::assertGreaterThanOrEqual( $minimum, $until );
		self::assertContains( [ 'warning', [ 'lease_seconds' => 30, 'effective_lease_seconds' => 415 ] ], $warnings );
	}

	/** @return array<string, array{Operation, string, list<string>, int}> */
	public static function leaseLoss(): array {
		return [
			'PUT expires in flight'        => [ Operation::Put, 'expired', [ 'PUT' ], 0 ],
			'PUT expires before retry'     => [ Operation::Put, 'retry', [ 'PUT' ], 0 ],
			'delete expires in flight'     => [ Operation::Delete, 'expired', [ 'DELETE' ], 1 ],
			'delete reclaimed in flight'   => [ Operation::Delete, 'reclaimed', [ 'DELETE' ], 1 ],
			'prefix expires after listing' => [ Operation::DeletePrefix, 'list', [ 'GET' ], 0 ],
			'prefix expires after delete'  => [ Operation::DeletePrefix, 'expired', [ 'GET', 'POST' ], 1 ],
			'prefix reclaimed in flight'   => [ Operation::DeletePrefix, 'reclaimed', [ 'GET', 'POST' ], 1 ],
		];
	}

	/**
	 * @dataProvider leaseLoss
	 * @param list<string> $methods
	 */
	public function test_lease_loss_suppresses_events_and_never_replays_a_confirmed_delete( Operation $operation, string $when, array $methods, int $deleted ): void {
		$site = get_current_blog_id();
		if ( Operation::Put === $operation ) {
			$this->writeSiteUpload( $site, 'lost.bin', 'test' );
		}
		$id = Operation::DeletePrefix === $operation
			? QueueApi::enqueueDeletePrefix( 987654, 'custom_module' )
			: QueueApi::enqueueItem( $site, 'lost.bin', 'custom_module', '', $operation );
		self::assertIsInt( $id );
		$events = 0;
		foreach ( [ 'item_sent', 'item_sent/custom_module' ] as $hook ) {
			add_action( 'pv/ms-offsite-backups/' . $hook, static function () use ( &$events ): void {
				$events++;
			} );
		}
		add_filter( 'pv/ms-offsite-backups/s3_credentials', static fn ( array $creds ): array => [ 'http_max_retries' => 2 ] + $creds, 20 );
		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ) use ( $id, $when ): S3Response {
				$this->s3Requests[] = $request;
				if ( 'GET' !== $request->method || 'list' === $when ) {
					Schema::db()->update( Schema::queueTable(), [ 'lease_until_gmt' => QueueTable::now( -5 ) ], [ 'id' => $id ] );
					if ( 'reclaimed' === $when ) {
						QueueTable::claim( $id, 300 );
					}
				}
				if ( 'GET' === $request->method ) {
					return new S3Response( 200, [], '<ListBucketResult><IsTruncated>false</IsTruncated><Contents><Key>wp-content/uploads/sites/987654/a.jpg</Key></Contents></ListBucketResult>' );
				}
				return new S3Response( 'retry' === $when ? 503 : 200, [], 'POST' === $request->method ? '<DeleteResult/>' : '' );
			},
			10,
			2
		);
		$run = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run );
		self::assertSame( $methods, array_column( $this->s3Requests, 'method' ) );
		self::assertSame( 0, $events );
		self::assertSame( $deleted, $run->deletedObjects );
		if ( $deleted > 0 && 'expired' === $when ) {
			self::assertNull( QueueTable::get( $id ) );
			self::assertSame( 1, $run->succeeded );
			return;
		}
		self::assertSame( 0, $run->succeeded );
		$pending = QueueTable::get( $id );
		self::assertInstanceOf( QueueItem::class, $pending );
		self::assertSame( QueueStatus::Processing, $pending->status );
		if ( 'reclaimed' === $when ) {
			self::assertSame( 2, $pending->attempts );
			self::assertNull( QueueTable::claim( $id, 300 ) );
		} else {
			self::assertIsString( QueueTable::claim( $id, 300 ) );
		}
	}

	/** @return array<string, array{string, list<string>}> */
	public static function multipartOutcomes(): array {
		$complete = [ 'POST', 'PUT', 'PUT', 'POST' ];

		return [
			'confirmed'           => [ 'ok', $complete ],
			'expired on part'     => [ 'expired', [ 'POST', 'PUT', 'DELETE' ] ],
			'stolen on complete'  => [ 'stolen', $complete ],
			'error in HTTP 200'   => [ 'error', [ ...$complete, 'DELETE' ] ],
			'truncated XML'       => [ 'truncated', [ ...$complete, 'DELETE' ] ],
			'incomplete result'   => [ 'incomplete', [ ...$complete, 'DELETE' ] ],
		];
	}

	/**
	 * @dataProvider multipartOutcomes
	 * @param list<string> $methods
	 */
	public function test_multipart_only_confirms_complete_upload_with_live_lease( string $outcome, array $methods ): void {
		$site = get_current_blog_id();
		$body = str_repeat( 'x', Config::MIN_MULTIPART_BYTES ) . 'tail';
		$this->writeSiteUpload( $site, 'large.bin', $body );
		$id = QueueApi::enqueueItem( $site, 'large.bin', 'custom_module' );
		self::assertIsInt( $id );
		$events = [];
		$observe = static function ( QueueItem $item, SendResult $result ) use ( &$events ): void {
			$events[] = [ $item->id, $result->toArray() ];
		};
		add_action( 'pv/ms-offsite-backups/item_sent/custom_module', $observe, 10, 2 );
		add_action( 'pv/ms-offsite-backups/item_sent', $observe, 10, 2 );
		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ) use ( $id, $outcome ): S3Response {
				unset( $pre );
				$this->s3Requests[] = $request;
				if ( str_contains( $request->url, 'uploads=' ) ) {
					return new S3Response( 200, [], '<InitiateMultipartUploadResult><UploadId>id</UploadId></InitiateMultipartUploadResult>' );
				}
				if ( 'DELETE' === $request->method ) {
					return new S3Response( 204, [], '' );
				}
				if ( 'PUT' === $request->method ) {
					if ( 'expired' === $outcome ) {
						Schema::db()->update( Schema::queueTable(), [ 'lease_until_gmt' => QueueTable::now( -10 ) ], [ 'id' => $id ] );
					}

					return new S3Response( 200, [ 'etag' => 'part', 'x-amz-version-id' => 'ignore' ], '' );
				}
				if ( 'stolen' === $outcome ) {
					Schema::db()->update( Schema::queueTable(), [ 'lease_token' => 'another-worker' ], [ 'id' => $id ] );
				}
				$xml = match ( $outcome ) {
					'error'      => '<Error><Code>InvalidPart</Code></Error>',
					'truncated'  => '<CompleteMultipartUploadResult>',
					'incomplete' => '<CompleteMultipartUploadResult/>',
					default      => '<CompleteMultipartUploadResult><ETag>"opaque-2"</ETag></CompleteMultipartUploadResult>',
				};

				return new S3Response( 200, [ 'X-Amz-Version-ID' => 'final' ], $xml );
			},
			10,
			2
		);

		$run = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run );
		self::assertSame( $methods, array_column( $this->s3Requests, 'method' ) );
		if ( 'ok' !== $outcome ) {
			self::assertSame( 0, $run->succeeded );
			self::assertSame( [], $events );
			$item = QueueTable::get( $id );
			self::assertInstanceOf( QueueItem::class, $item );
			if ( 'error' === $outcome ) {
				self::assertSame( 's3_invalidpart', $item->lastErrorCode );
			}

			return;
		}

		self::assertSame( 1, $run->succeeded );
		self::assertCount( 2, $events );
		self::assertSame( $events[0], $events[1] );
		self::assertSame( $id, $events[0][0] );
		self::assertSame( 'final', $events[0][1]['version_id'] );
		self::assertSame( 'opaque-2', $events[0][1]['etag'] );
		self::assertSame( strlen( $body ), $events[0][1]['size_bytes'] );
		self::assertSame( hash( 'sha256', $body ), $events[0][1]['sha256'] );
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
		$sent = [];
		add_action(
			'pv/ms-offsite-backups/item_sent',
			static function ( QueueItem $item, SendResult $result ) use ( &$sent ): void {
				$sent[] = [ $item->operation, $result->objectsDeleted, $result->versionId, $result->sizeBytes, $result->sha256 ];
			},
			10,
			2
		);
		$override = Sender::processQueue( [ 'allow_mass_delete' => true ] );
		self::assertSame( [ [ Operation::DeletePrefix, 3, null, null, null ] ], $sent );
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

	public function test_each_item_sent_action_gets_a_full_lease_after_a_slow_put(): void {
		$site = get_current_blog_id();
		$this->writeSiteUpload( $site, 'slow-listener.bin', 'ok' );
		$id = QueueApi::enqueueItem( $site, 'slow-listener.bin', 'custom_module' );
		self::assertIsInt( $id );

		// The request and module action each fit the 300s lease, but together exceed it.
		add_filter( 'pv/ms-offsite-backups/s3_pre_http_request', function ( mixed $pre, S3Request $request ) use ( $id ): S3Response {
			$this->s3Requests[] = $request;
			self::elapseLeaseTime( $id, 110 );
			return new S3Response( 200, [], '' );
		}, 10, 2 );

		$deadlines = [];
		add_action( 'pv/ms-offsite-backups/item_sent/custom_module', static function ( QueueItem $item ) use ( &$deadlines ): void {
			$deadlines['module'] = QueueTable::get( $item->id )?->leaseUntilGmt;
			self::elapseLeaseTime( $item->id, 210 );
		} );
		add_action( 'pv/ms-offsite-backups/item_sent', static function ( QueueItem $item ) use ( &$deadlines ): void {
			$deadlines['global'] = QueueTable::get( $item->id )?->leaseUntilGmt;
		} );

		$minimum = QueueTable::now( 300 );
		$run = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run );
		self::assertSame( [ 'module', 'global' ], array_keys( $deadlines ) );
		self::assertGreaterThanOrEqual( $minimum, $deadlines['module'] );
		self::assertGreaterThanOrEqual( $minimum, $deadlines['global'] );
		self::assertSame( [ 'PUT' ], array_column( $this->s3Requests, 'method' ) );
		self::assertSame( 1, $run->succeeded );
		self::assertNull( QueueTable::get( $id ) );
	}

	/** @return array<string, array{bool}> */
	public static function listenerLeaseLoss(): array {
		return [ 'expired' => [ false ], 'reclaimed' => [ true ] ];
	}

	/** @dataProvider listenerLeaseLoss */
	public function test_lease_loss_in_module_listener_keeps_put_recoverable( bool $reclaimed ): void {
		$site = get_current_blog_id();
		$this->writeSiteUpload( $site, 'listener.bin', 'ok' );
		$id = QueueApi::enqueueItem( $site, 'listener.bin', 'custom_module' );
		self::assertIsInt( $id );
		$global_calls = did_action( 'pv/ms-offsite-backups/item_sent' );
		add_filter( 'pv/ms-offsite-backups/s3_pre_http_request', static fn (): S3Response => new S3Response( 200, [], '' ) );
		$listener = static function ( QueueItem $item ) use ( $reclaimed ): void {
			Schema::db()->update( Schema::queueTable(), [ 'lease_until_gmt' => QueueTable::now( -5 ) ], [ 'id' => $item->id ] );
			if ( $reclaimed ) {
				QueueTable::claim( $item->id, 300 );
			}
		};
		add_action( 'pv/ms-offsite-backups/item_sent/custom_module', $listener );

		$run = Sender::processQueue();
		remove_action( 'pv/ms-offsite-backups/item_sent/custom_module', $listener );
		self::assertInstanceOf( RunResult::class, $run );
		self::assertSame( $global_calls, did_action( 'pv/ms-offsite-backups/item_sent' ) );
		self::assertSame( 0, $run->succeeded );
		self::assertSame( $reclaimed ? 2 : 1, QueueTable::get( $id )?->attempts );

		if ( ! $reclaimed ) {
			$retry = Sender::processQueue();
			self::assertInstanceOf( RunResult::class, $retry );
			self::assertSame( 1, $retry->succeeded );
			self::assertSame( $global_calls + 1, did_action( 'pv/ms-offsite-backups/item_sent' ) );
			self::assertNull( QueueTable::get( $id ) );
		}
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

	private static function elapseLeaseTime( int $id, int $seconds ): void {
		$wpdb    = Schema::db();
		$updated = $wpdb->query( $wpdb->prepare(
			'UPDATE %i SET lease_until_gmt = DATE_SUB(lease_until_gmt, INTERVAL %d SECOND) WHERE id = %d',
			Schema::queueTable(),
			$seconds,
			$id
		) ?? '' );
		self::assertSame( 1, $updated );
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

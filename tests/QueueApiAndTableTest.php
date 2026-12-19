<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Tests;

use PV\MsOffsiteBackups\Config;
use PV\MsOffsiteBackups\Queue\Operation;
use PV\MsOffsiteBackups\Queue\PathResolver;
use PV\MsOffsiteBackups\Queue\QueueApi;
use PV\MsOffsiteBackups\Queue\QueueItem;
use PV\MsOffsiteBackups\Queue\QueueStats;
use PV\MsOffsiteBackups\Queue\QueueStatus;
use PV\MsOffsiteBackups\Queue\QueueTable;
use PV\MsOffsiteBackups\Schema;
use WP_Error;
use WP_UnitTestCase;

final class QueueApiAndTableTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Config::reset();
		Schema::createTables();
		$this->truncateQueue();
	}

	public function tear_down(): void {
		remove_all_filters( 'pv/ms-offsite-backups/config' );
		remove_all_filters( 'pv/ms-offsite-backups/s3_key' );
		add_filter( 'pv/ms-offsite-backups/config', [ Config::class, 'defaults' ], 0 );
		Config::reset();
		$this->truncateQueue();
		parent::tear_down();
	}

	public function test_subsite_and_main_site_s3_keys_mirror_vip_layout(): void {
		$main_id    = get_main_site_id();
		$subsite_id = self::factory()->blog->create();

		$main_item_id = apply_filters(
			'pv/ms-offsite-backups/queue_item',
			null,
			[
				'blog_id'       => $main_id,
				'relative_path' => '/2026/12/main-logo.png',
				'module'        => 'native_media',
				'object_ref'    => '10',
			]
		);
		self::assertIsInt( $main_item_id );

		$sub_item_id = apply_filters(
			'pv/ms-offsite-backups/queue_item',
			null,
			[
				'blog_id'       => $subsite_id,
				'relative_path' => '2026/12/sub-logo.png',
				'module'        => 'gravity_forms',
				'object_ref'    => 'entry:99',
			]
		);
		self::assertIsInt( $sub_item_id );

		$main_item = QueueTable::get( $main_item_id );
		$sub_item  = QueueTable::get( $sub_item_id );

		self::assertInstanceOf( QueueItem::class, $main_item );
		self::assertInstanceOf( QueueItem::class, $sub_item );
		self::assertSame( 'wp-content/uploads/2026/12/main-logo.png', $main_item->s3Key );
		self::assertSame( sprintf( 'wp-content/uploads/sites/%d/2026/12/sub-logo.png', $subsite_id ), $sub_item->s3Key );
		self::assertSame( 'gravity_forms', $sub_item->module );
		self::assertSame( 'entry:99', $sub_item->objectRef );
	}

	public function test_read_only_key_lookup_shares_enqueue_context_and_validation(): void {
		$hook = 'pv/ms-offsite-backups/resolve_s3_key';
		$path = '/2026//12/Logo.png';
		add_filter( 'pv/ms-offsite-backups/config', static fn ( array $config ): array => [ 's3_key_prefix' => 'prod/' ] + $config );
		Config::reset();
		self::assertSame( 'prod/wp-content/uploads/2026/12/Logo.png', apply_filters( $hook, null, get_main_site_id(), $path ) );
		foreach ( [ 12, 123 ] as $id ) {
			self::assertSame( "prod/wp-content/uploads/sites/{$id}/2026/12/Logo.png", apply_filters( $hook, null, $id, $path ) );
		}
		foreach ( [ '', '/', '../escape', 'a/./file', "bad\0", "a\nb", 'a\\b', 'https://invalid/file', 'dir/', str_repeat( 'x', 1025 ), [] ] as $bad ) {
			self::assertInstanceOf( WP_Error::class, apply_filters( $hook, null, 12, $bad ) );
		}
		add_filter(
			'pv/ms-offsite-backups/s3_key',
			static fn ( string $key, int $id, string $relative, string $module, string $ref ): string =>
				'bad' === $module ? '../bad' : "{$module}/{$ref}/{$id}/{$relative}/{$key}",
			10,
			5
		);
		self::assertInstanceOf( WP_Error::class, apply_filters( $hook, null, 12, $path, 'bad' ) );
		self::assertSame( 'native_media//12/2026/12/Logo.png/prod/wp-content/uploads/sites/12/2026/12/Logo.png', apply_filters( $hook, null, 12, $path ) );
		$resolved = apply_filters( $hook, null, 12, $path, ' portfolio ', 17 );
		self::assertSame( 'portfolio/17/12/2026/12/Logo.png/prod/wp-content/uploads/sites/12/2026/12/Logo.png', $resolved );
		self::assertSame( 0, QueueTable::stats()->total );
		$item_id = QueueApi::enqueueItem( 12, $path, ' portfolio ', 17 );
		self::assertIsInt( $item_id );
		self::assertSame( $resolved, QueueTable::get( $item_id )?->s3Key );
	}

	public function test_lookup_and_queue_filters_normalize_once_and_use_identical_keys(): void {
		self::assertFalse( apply_filters( 'default_site_option_main_site', false ) );
		$paths = [];
		add_filter(
			'pv/ms-offsite-backups/s3_key',
			static function ( string $key, int $site, string $path ) use ( &$paths ): string {
				$paths[] = $path;
				return "custom/{$site}/{$key}";
			},
			10,
			3
		);

		$path = '/ / /photo.jpg';
		$item = [ 'blog_id' => 12, 'relative_path' => $path, 'module' => 'custom_module' ];
		$key  = apply_filters( 'pv/ms-offsite-backups/resolve_s3_key', null, 12, $path, 'custom_module' );
		self::assertSame( 'custom/12/wp-content/uploads/sites/12/photo.jpg', $key );
		$id = apply_filters( 'pv/ms-offsite-backups/queue_item', null, $item );
		self::assertIsInt( $id );
		$queued = QueueTable::get( $id );
		self::assertInstanceOf( QueueItem::class, $queued );
		self::assertSame( $key, $queued->s3Key );
		self::assertSame( 'photo.jpg', $queued->relativePath );
		$batch = apply_filters( 'pv/ms-offsite-backups/queue_many', null, [ $item ] );
		self::assertSame( [ 'queued' => 0, 'skipped' => 1, 'errors' => [] ], $batch );
		self::assertSame( [ 'photo.jpg', 'photo.jpg', 'photo.jpg' ], $paths );
		foreach ( [ '/ / /../escape', '/ / /https://invalid/file', '/ / /' ] as $bad ) {
			self::assertInstanceOf( WP_Error::class, apply_filters( 'pv/ms-offsite-backups/resolve_s3_key', null, 12, $bad ) );
			self::assertInstanceOf( WP_Error::class, apply_filters( 'pv/ms-offsite-backups/queue_item', null, [ 'relative_path' => $bad ] + $item ) );
		}
	}

	public function test_expired_lease_cannot_be_renewed_or_confirmed(): void {
		$id = QueueApi::enqueueItem( 12, 'expired.jpg', 'custom_module' );
		self::assertIsInt( $id );
		$token = QueueTable::claim( $id, 300 );
		self::assertIsString( $token );
		self::assertTrue( QueueTable::holdsLease( $id, $token ) );
		// Same-second renewals can report zero changed rows for a valid token.
		self::assertTrue( QueueTable::renewLease( $id, $token, 300 ) );
		self::assertTrue( QueueTable::renewLease( $id, $token, 300 ) );
		Schema::db()->update( Schema::queueTable(), [ 'lease_until_gmt' => QueueTable::now( -10 ) ], [ 'id' => $id ] );
		self::assertFalse( QueueTable::holdsLease( $id, $token ) );
		self::assertFalse( QueueTable::renewLease( $id, $token, 300 ) );
		$next = QueueTable::claim( $id, 300 );
		self::assertIsString( $next );
		self::assertNotSame( $token, $next );
		self::assertFalse( QueueTable::renewLease( $id, $token, 300 ) );
		self::assertTrue( QueueTable::holdsLease( $id, $next ) );
	}

	public function test_site_status_is_exact_complete_and_read_only(): void {
		$batch = [];
		for ( $i = 1; $i <= 1001; $i++ ) {
			$batch[] = [ 'blog_id' => 12, 'module' => 'native_media', 'relative_path' => "batch/{$i}.jpg" ];
		}
		self::assertSame( 1001, QueueApi::enqueueMany( $batch )['queued'] );
		QueueApi::enqueueItem( 123, 'batch/1.jpg', 'native_media' );
		QueueApi::enqueueItem( 12, 'gone.jpg', 'native_media', '', Operation::Delete );
		$wpdb = Schema::db();
		foreach ( [ 'stale', 'live', 'failed' ] as $state ) {
			$id = QueueApi::enqueueItem( 12, "{$state}.jpg", 'portfolio' );
			self::assertIsInt( $id );
			$lease = QueueTable::claim( $id, 300 );
			self::assertIsString( $lease );
			if ( 'stale' === $state ) {
				$wpdb->update( Schema::queueTable(), [ 'lease_until_gmt' => QueueTable::now( -60 ), 'created_gmt' => '2020-01-01 00:00:00' ], [ 'id' => $id ] );
			} elseif ( 'failed' === $state ) {
				self::assertTrue( QueueTable::markFailed( $id, $lease, 'error', 'failure' ) );
				$wpdb->update( Schema::queueTable(), [ 'created_gmt' => '2019-01-01 00:00:00' ], [ 'id' => $id ] );
			}
		}

		$queries = [];
		$record = static function ( string $query ) use ( &$queries ): string {
			$queries[] = $query;

			return $query;
		};
		$unexpected = static function (): never {
			self::fail( 'Read attempted to switch sites, resolve credentials or send HTTP.' );
		};
		$hooks = [ 'switch_blog', 'pv/ms-offsite-backups/s3_credentials', 'pv/ms-offsite-backups/s3_pre_http_request', 'pre_http_request' ];
		foreach ( $hooks as $hook ) {
			add_action( $hook, $unexpected );
		}
		add_filter( 'query', $record );
		try {
			$status = apply_filters( 'pv/ms-offsite-backups/get_site_status', null, '12' );
			$key = apply_filters( 'pv/ms-offsite-backups/resolve_s3_key', null, 12, 'batch/1.jpg' );
		} finally {
			remove_filter( 'query', $record );
			foreach ( $hooks as $hook ) {
				remove_action( $hook, $unexpected );
			}
		}
		self::assertSame( 'wp-content/uploads/sites/12/batch/1.jpg', $key );
		foreach ( $queries as $query ) {
			self::assertMatchesRegularExpression( '/^(SELECT|SHOW) /i', $query );
		}
		$aggregates = array_values( array_filter( $queries, static fn ( string $sql ): bool => str_contains( $sql, 'GROUP BY module, operation' ) ) );
		self::assertCount( 1, $aggregates );
		self::assertStringContainsString( 'WHERE blog_id = 12', $aggregates[0] );
		self::assertStringNotContainsString( 'LIMIT', $aggregates[0] );
		$plan = $wpdb->get_row( 'EXPLAIN ' . $aggregates[0], ARRAY_A );
		self::assertIsArray( $plan );
		self::assertSame( 'blog_op_key', $plan['key'] );

		self::assertIsArray( $status );
		self::assertTrue( $status['available'] );
		self::assertSame( 12, $status['blog_id'] );
		self::assertSame( 1002, $status['queued'] );
		self::assertSame( 2, $status['processing'] );
		self::assertSame( 1, $status['stale_leases'] );
		self::assertSame( 1, $status['failed'] );
		self::assertSame( 1005, $status['total'] );
		self::assertSame( '2020-01-01 00:00:00', $status['oldest_pending_gmt'] );
		$groups = $status['groups'];
		self::assertIsArray( $groups );
		self::assertSame( [ 'native_media', 'native_media', 'portfolio' ], array_column( $groups, 'module' ) );
		self::assertSame( [ 'delete', 'put', 'put' ], array_column( $groups, 'operation' ) );
		self::assertSame( [ 1, 1001, 0 ], array_column( $groups, 'queued' ) );
		self::assertSame( [ 0, 0, 2 ], array_column( $groups, 'processing' ) );
		self::assertSame( [ 0, 0, 1 ], array_column( $groups, 'stale_leases' ) );
		self::assertSame( [ 0, 0, 1 ], array_column( $groups, 'failed' ) );
		self::assertSame( 1006, QueueTable::stats()->total );
	}

	public function test_archived_secondary_network_and_removed_blog_status(): void {
		$network = self::factory()->network->create_and_get();
		$site = self::factory()->blog->create( [ 'network_id' => $network->id, 'domain' => $network->domain, 'path' => $network->path ] );
		update_blog_status( $site, 'archived', '1' );
		QueueApi::enqueueItem( $site, 'image.jpg', 'native_media' );
		$hook = 'pv/ms-offsite-backups/get_site_status';
		$archived = apply_filters( $hook, null, $site );
		self::assertIsArray( $archived );
		self::assertSame( 1, $archived['queued'] );
		self::assertSame( "wp-content/uploads/sites/{$site}/image.jpg", apply_filters( 'pv/ms-offsite-backups/resolve_s3_key', null, $site, 'image.jpg' ) );

		// Force a cold root lookup while the caller is on another network.
		delete_network_option( $network->id, 'main_site' );
		$primary = static fn (): int => $network->id;
		add_filter( 'get_main_network_id', $primary );
		try {
			self::assertSame( 'wp-content/uploads/image.jpg', apply_filters( 'pv/ms-offsite-backups/resolve_s3_key', null, $site, 'image.jpg' ) );
			self::assertFalse( get_network_option( $network->id, 'main_site' ) );
		} finally {
			remove_filter( 'get_main_network_id', $primary );
		}

		$removed = self::factory()->blog->create();
		self::assertNotWPError( wp_delete_site( $removed ) );
		$status = apply_filters( $hook, null, $removed );
		self::assertIsArray( $status );
		self::assertSame( 1, $status['total'] );
		self::assertIsArray( $status['groups'] );
		self::assertSame( [ 'delete_prefix' ], array_column( $status['groups'], 'operation' ) );
		$empty = apply_filters( $hook, null, 999999 );
		self::assertIsArray( $empty );
		self::assertTrue( $empty['available'] );
		self::assertSame( 0, $empty['total'] );
		self::assertNull( $empty['oldest_pending_gmt'] );
		self::assertSame( [], $empty['groups'] );
	}

	public function test_read_errors_do_not_fall_back_to_another_site_or_an_empty_queue(): void {
		$hook = 'pv/ms-offsite-backups/get_site_status';
		foreach ( [ null, false, true, 0, -12, 12.5, '012', ' 12', '12abc', '1e2', '9999999999999999999999999', [] ] as $bad ) {
			foreach ( [ $hook, 'pv/ms-offsite-backups/resolve_s3_key' ] as $read ) {
				$result = apply_filters( $read, null, $bad, 'photo.png' );
				self::assertInstanceOf( WP_Error::class, $result );
				self::assertSame( 'invalid_blog_id', $result->get_error_code() );
			}
		}

		foreach ( [ 'SHOW COLUMNS' => 'queue_schema_unavailable', 'GROUP BY module, operation' => 'queue_query_failed' ] as $needle => $code ) {
			$fail = static fn ( string $sql ): string => str_contains( $sql, $needle ) ? 'SELECT * FROM pv_missing_test_table' : $sql;
			add_filter( 'query', $fail );
			try {
				$result = apply_filters( $hook, null, 12 );
				self::assertInstanceOf( WP_Error::class, $result );
				self::assertSame( $code, $result->get_error_code() );
				self::assertSame( 12, $result->get_error_data() );
			} finally {
				remove_filter( 'query', $fail );
			}
		}
	}

	public function test_path_and_prefix_validation_rejects_unsafe_inputs(): void {
		$subsite_id = self::factory()->blog->create();

		self::assertInstanceOf( WP_Error::class, QueueApi::enqueueItem( $subsite_id, '../secret.php', 'native_media' ) );
		self::assertInstanceOf( WP_Error::class, QueueApi::enqueueItem( $subsite_id, '2026/12/ok.jpg', 'INVALID MODULE!' ) );
		self::assertInstanceOf( WP_Error::class, QueueApi::enqueueDeletePrefix( get_main_site_id() ) );

		// Prefix shape validation rejects arbitrary prefixes or mismatched blog IDs.
		self::assertInstanceOf( WP_Error::class, PathResolver::validateDeletePrefix( 'wp-content/uploads/', $subsite_id ) );
		self::assertInstanceOf( WP_Error::class, PathResolver::validateDeletePrefix( 'wp-content/uploads/sites/999999/', $subsite_id ) );
		self::assertNull( PathResolver::validateDeletePrefix( sprintf( 'wp-content/uploads/sites/%d/', $subsite_id ), $subsite_id ) );
	}

	public function test_deduplication_and_opposite_intent_superseding(): void {
		$subsite_id = self::factory()->blog->create();

		// Duplicate PUT returns existing ID.
		$first = QueueApi::enqueueItem( $subsite_id, '2026/12/photo.jpg', 'native_media', '1' );
		$again = QueueApi::enqueueItem( $subsite_id, '2026/12/photo.jpg', 'native_media', '1' );
		self::assertIsInt( $first );
		self::assertSame( $first, $again );

		// Enqueueing DELETE supersedes unsent queued PUT.
		$delete_id = QueueApi::enqueueItem( $subsite_id, '2026/12/photo.jpg', 'native_media', '1', Operation::Delete );
		self::assertIsInt( $delete_id );
		self::assertNull( QueueTable::get( $first ) );
		self::assertInstanceOf( QueueItem::class, QueueTable::get( $delete_id ) );

		// Enqueueing PUT again supersedes unsent queued DELETE.
		$re_put_id = QueueApi::enqueueItem( $subsite_id, '2026/12/photo.jpg', 'native_media', '1', Operation::Put );
		self::assertIsInt( $re_put_id );
		self::assertNull( QueueTable::get( $delete_id ) );
		self::assertInstanceOf( QueueItem::class, QueueTable::get( $re_put_id ) );

		// Enqueueing delete_prefix supersedes all unsent queued items for that site.
		$prefix_id = QueueApi::enqueueDeletePrefix( $subsite_id );
		self::assertIsInt( $prefix_id );
		self::assertNull( QueueTable::get( $re_put_id ) );
		self::assertInstanceOf( QueueItem::class, QueueTable::get( $prefix_id ) );
	}

	public function test_batch_enqueue_skips_duplicates_and_reports_invalid_rows(): void {
		$subsite_id = self::factory()->blog->create();

		$batch = [
			[
				'blog_id'       => $subsite_id,
				'relative_path' => '2026/12/one.jpg',
				'module'        => 'portfolio',
				'object_ref'    => '1',
			],
			[
				'blog_id'       => $subsite_id,
				'relative_path' => '2026/12/one.jpg', // Duplicate within batch.
				'module'        => 'portfolio',
				'object_ref'    => '1',
			],
			[
				'blog_id'       => $subsite_id,
				'relative_path' => '2026/12/two.jpg',
				'module'        => 'portfolio',
				'object_ref'    => '2',
			],
			[
				'blog_id'       => $subsite_id,
				'relative_path' => '../bad.jpg', // Invalid path.
				'module'        => 'portfolio',
				'object_ref'    => '3',
			],
		];

		$first_run = apply_filters( 'pv/ms-offsite-backups/queue_many', null, $batch );
		self::assertIsArray( $first_run );
		self::assertSame( 2, $first_run['queued'] );
		self::assertSame( 1, $first_run['skipped'] );
		self::assertIsArray( $first_run['errors'] );
		self::assertCount( 1, $first_run['errors'] );

		// Re-running same batch skips both already-queued items.
		$second_run = apply_filters( 'pv/ms-offsite-backups/queue_many', null, array_slice( $batch, 0, 3 ) );
		self::assertIsArray( $second_run );
		self::assertSame( 0, $second_run['queued'] );
		self::assertSame( 3, $second_run['skipped'] );
	}

	public function test_atomic_leases_status_metrics_and_requeue_failed(): void {
		$subsite_id = self::factory()->blog->create();

		$item_id = QueueApi::enqueueItem( $subsite_id, '2026/12/doc.pdf', 'native_media', '55' );
		self::assertIsInt( $item_id );

		$lease = QueueTable::claim( $item_id, 300 );
		self::assertIsString( $lease );
		self::assertNull( QueueTable::claim( $item_id, 300 ) );
		self::assertFalse( QueueTable::deleteWithLease( $item_id, 'wrong-token' ) );

		// Mark failed, inspect status, then requeue via filter.
		self::assertTrue( QueueTable::markFailed( $item_id, $lease, 's3_http_500', 'Server error' ) );

		$stats = apply_filters( 'pv/ms-offsite-backups/get_status', null );
		self::assertInstanceOf( QueueStats::class, $stats );
		self::assertSame( 0, $stats->queued );
		self::assertSame( 1, $stats->failed );
		self::assertSame( 1, $stats->total );
		self::assertSame( 1, $stats->byModule['native_media']['failed'] );

		// Missing selector is refused.
		self::assertInstanceOf( WP_Error::class, apply_filters( 'pv/ms-offsite-backups/requeue_failed', null, [] ) );

		$requeued = apply_filters( 'pv/ms-offsite-backups/requeue_failed', null, [ 'module' => 'native_media' ] );
		self::assertSame( 1, $requeued );

		$item = QueueTable::get( $item_id );
		self::assertInstanceOf( QueueItem::class, $item );
		self::assertSame( QueueStatus::Queued, $item->status );
		self::assertSame( 0, $item->attempts );
		self::assertSame( '', $item->lastErrorCode );
	}

	public function test_case_variant_keys_stay_distinct_and_failed_conflicts_are_superseded(): void {
		$subsite_id = self::factory()->blog->create();

		// Case-variant S3 keys are distinct rows (utf8mb4_bin collation + dedupe hash).
		$upper = QueueApi::enqueueItem( $subsite_id, '2026/12/Logo.jpg', 'native_media', '1' );
		$lower = QueueApi::enqueueItem( $subsite_id, '2026/12/logo.jpg', 'native_media', '2' );
		self::assertIsInt( $upper );
		self::assertIsInt( $lower );
		self::assertNotSame( $upper, $lower );

		// Failed DELETE is superseded by a new PUT so requeue --all cannot replay it.
		$del_id = QueueApi::enqueueItem( $subsite_id, '2026/12/reborn.jpg', 'native_media', '3', Operation::Delete );
		self::assertIsInt( $del_id );
		$lease = QueueTable::claim( $del_id, 300 );
		self::assertIsString( $lease );
		self::assertTrue( QueueTable::markFailed( $del_id, $lease, 's3_accessdenied', 'Denied' ) );

		$put_id = QueueApi::enqueueItem( $subsite_id, '2026/12/reborn.jpg', 'native_media', '4', Operation::Put );
		self::assertIsInt( $put_id );
		self::assertNull( QueueTable::get( $del_id ) );

		$requeued = QueueTable::requeueFailed();
		self::assertSame( 0, $requeued );
	}

	public function test_processing_row_allows_followup_queue_item_and_serializes_same_key(): void {
		$subsite_id = self::factory()->blog->create();

		$first = QueueApi::enqueueItem( $subsite_id, '2026/12/inplace.jpg', 'native_media', '10', Operation::Put );
		self::assertIsInt( $first );

		$lease = QueueTable::claim( $first, 300 );
		self::assertIsString( $lease );

		// Requeueing while the first PUT is processing creates a distinct follow-up row.
		$second = QueueApi::enqueueItem( $subsite_id, '2026/12/inplace.jpg', 'native_media', '10', Operation::Put );
		self::assertIsInt( $second );
		self::assertNotSame( $first, $second );

		// While the first row holds a live lease, nextRunnable() skips the follow-up row for the same key.
		self::assertNull( $this->nextQueuedItem() );

		// Once the first row finishes, the follow-up row immediately becomes runnable.
		self::assertTrue( QueueTable::deleteWithLease( $first, $lease ) );
		$next = $this->nextQueuedItem();
		self::assertInstanceOf( QueueItem::class, $next );
		self::assertSame( $second, $next->id );
	}

	private function nextQueuedItem(): ?QueueItem {
		return QueueTable::nextRunnable();
	}

	public function test_do_action_style_queue_delete_prefix_preserves_arguments(): void {
		$subsite_id = self::factory()->blog->create();

		do_action( 'pv/ms-offsite-backups/queue_delete_prefix', $subsite_id, 'custom_cleanup', 'site-ref-1' );

		$item = QueueTable::nextRunnable();
		self::assertInstanceOf( QueueItem::class, $item );
		self::assertSame( Operation::DeletePrefix, $item->operation );
		self::assertSame( $subsite_id, $item->blogId );
		self::assertSame( 'custom_cleanup', $item->module );
		self::assertSame( 'site-ref-1', $item->objectRef );
	}

	private function truncateQueue(): void {
		$wpdb = Schema::db();
		$sql  = $wpdb->prepare( 'DELETE FROM %i', Schema::queueTable() );
		if ( null !== $sql ) {
			$wpdb->query( $sql );
		}
	}
}

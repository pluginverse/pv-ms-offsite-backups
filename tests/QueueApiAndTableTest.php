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

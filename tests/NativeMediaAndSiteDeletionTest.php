<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Tests;

use PV\MsOffsiteBackups\Config;
use PV\MsOffsiteBackups\Modules\NativeMedia;
use PV\MsOffsiteBackups\Multisite;
use PV\MsOffsiteBackups\Queue\Operation;
use PV\MsOffsiteBackups\Queue\QueueItem;
use PV\MsOffsiteBackups\Queue\QueueTable;
use PV\MsOffsiteBackups\S3\S3Request;
use PV\MsOffsiteBackups\S3\S3Response;
use PV\MsOffsiteBackups\Schema;
use PV\MsOffsiteBackups\Sender\RunResult;
use PV\MsOffsiteBackups\Sender\Sender;
use PV\MsOffsiteBackups\Sender\SendResult;
use WP_UnitTestCase;

final class NativeMediaAndSiteDeletionTest extends WP_UnitTestCase {

	/** @var array<string, string> */
	private array $s3Bucket = [];

	/** @var list<string> */
	private array $createdFiles = [];

	public function set_up(): void {
		parent::set_up();

		Config::reset();
		Schema::createTables();
		$this->truncateQueue();
		$this->s3Bucket     = [];
		$this->createdFiles = [];

		add_filter( 'pv/ms-offsite-backups/s3_retry_delay_ms', static fn (): int => 0 );
		add_filter(
			'pv/ms-offsite-backups/s3_credentials',
			static fn ( array $creds ): array => [
				'bucket'            => 'vip-media-backups',
				'region'            => 'us-east-1',
				'access_key_id'     => 'AKIAEXAMPLE',
				'secret_access_key' => 'SECRETEXAMPLE',
				'http_max_retries'  => 0,
			] + $creds
		);

		$this->installInMemoryS3();
	}

	public function tear_down(): void {
		remove_all_filters( 'pv/ms-offsite-backups/config' );
		remove_all_filters( 'pv/ms-offsite-backups/s3_credentials' );
		remove_all_filters( 'pv/ms-offsite-backups/s3_pre_http_request' );
		remove_all_filters( 'pv/ms-offsite-backups/s3_retry_delay_ms' );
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

	public function test_attachment_upload_edit_replace_and_delete_end_to_end(): void {
		$subsite_id = self::factory()->blog->create();

		$attachment_id = Multisite::withSite(
			$subsite_id,
			function () use ( $subsite_id ): int {
				$path = $this->writeSiteUpload( $subsite_id, '2026/12/hero.jpg', 'original-image-bytes' );
				$id   = wp_insert_attachment(
					[
						'post_title'     => 'Hero',
						'post_mime_type' => 'image/jpeg',
						'post_status'    => 'inherit',
					],
					$path
				);
				self::assertGreaterThan( 0, $id );

				return $id;
			}
		);

		// Upload queued a PUT item.
		self::assertSame( 1, QueueTable::stats()->queued );

		// Draining sends original file to S3 and stamps backup_sent_at.
		$receipts = [];
		$observer = static function ( QueueItem $item, SendResult $result ) use ( &$receipts ): void {
			$receipts[] = [ $item->blogId, $item->objectRef, $result->s3Key, $result->sizeBytes, $result->sha256 ];
		};
		add_action( 'pv/ms-offsite-backups/item_sent/native_media', $observer, 20, 2 );
		try {
			$run1 = Sender::processQueue();
		} finally {
			remove_action( 'pv/ms-offsite-backups/item_sent/native_media', $observer, 20 );
		}
		self::assertInstanceOf( RunResult::class, $run1 );
		self::assertSame( 1, $run1->succeeded );

		$expected_key = sprintf( 'wp-content/uploads/sites/%d/2026/12/hero.jpg', $subsite_id );
		self::assertSame( 'original-image-bytes', $this->s3Bucket[ $expected_key ] ?? null );
		self::assertSame(
			[ [ $subsite_id, (string) $attachment_id, $expected_key, strlen( 'original-image-bytes' ), hash( 'sha256', 'original-image-bytes' ) ] ],
			$receipts
		);

		$first_sent_at = Multisite::withSite(
			$subsite_id,
			static fn (): mixed => get_post_meta( $attachment_id, 'backup_sent_at', true )
		);
		self::assertIsNumeric( $first_sent_at );
		self::assertGreaterThan( 0, (int) $first_sent_at );

		// Editing / replacing _wp_attached_file clears backup_sent_at and queues the new file.
		Multisite::withSite(
			$subsite_id,
			function () use ( $subsite_id, $attachment_id ): void {
				$edited = $this->writeSiteUpload( $subsite_id, '2026/12/hero-e123.jpg', 'edited-image-bytes' );
				update_attached_file( $attachment_id, $edited );

				self::assertSame( '', get_post_meta( $attachment_id, 'backup_sent_at', true ) );
			}
		);

		$run2 = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run2 );
		self::assertSame( 1, $run2->succeeded );

		$edited_key = sprintf( 'wp-content/uploads/sites/%d/2026/12/hero-e123.jpg', $subsite_id );
		self::assertSame( 'edited-image-bytes', $this->s3Bucket[ $edited_key ] ?? null );

		$second_sent_at = Multisite::withSite(
			$subsite_id,
			static fn (): mixed => get_post_meta( $attachment_id, 'backup_sent_at', true )
		);
		self::assertIsNumeric( $second_sent_at );
		self::assertGreaterThanOrEqual( (int) $first_sent_at, (int) $second_sent_at );

		// In-place file replace via requeue hook clears meta and re-uploads the updated bytes.
		Multisite::withSite(
			$subsite_id,
			function () use ( $subsite_id, $attachment_id ): void {
				$this->writeSiteUpload( $subsite_id, '2026/12/hero-e123.jpg', 'replaced-in-place-bytes' );
				$queued = apply_filters( 'pv/ms-offsite-backups/native_media/requeue_attachment', null, $attachment_id, $subsite_id );
				self::assertIsInt( $queued );
				self::assertSame( '', get_post_meta( $attachment_id, 'backup_sent_at', true ) );
			}
		);

		$run3 = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run3 );
		self::assertSame( 1, $run3->succeeded );
		self::assertSame( 'replaced-in-place-bytes', $this->s3Bucket[ $edited_key ] ?? null );

		// Permanently deleting the attachment queues an S3 delete and hides it in S3.
		Multisite::withSite(
			$subsite_id,
			static function () use ( $attachment_id ): void {
				wp_delete_attachment( $attachment_id, true );
			}
		);

		$run4 = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run4 );
		self::assertSame( 1, $run4->succeeded );
		self::assertSame( 1, $run4->deletedObjects );
		self::assertArrayNotHasKey( $edited_key, $this->s3Bucket );
	}

	public function test_archiving_site_preserves_backup_and_deleting_site_prunes_prefix(): void {
		$subsite_id = self::factory()->blog->create();

		// Seed S3 with both native media and a downstream module's files for this subsite,
		// plus a file on another site that must stay untouched.
		$site_prefix = sprintf( 'wp-content/uploads/sites/%d/', $subsite_id );
		$other_key   = 'wp-content/uploads/sites/999/2026/12/keep-me.jpg';

		$this->s3Bucket[ $site_prefix . '2026/12/logo.png' ]            = 'logo';
		$this->s3Bucket[ $site_prefix . 'gravity_forms/1/upload.pdf' ]  = 'pdf';
		$this->s3Bucket[ $other_key ]                                   = 'untouched';

		// Archiving does NOT queue a delete_prefix!
		update_blog_status( $subsite_id, 'archived', '1' );
		self::assertSame( 0, QueueTable::stats()->total );

		// Archived site IS still included when enumerating sites for backfill!
		$network_site_ids = iterator_to_array( Multisite::iterateSiteIds(), false );
		self::assertContains( $subsite_id, $network_site_ids );

		// Permanently deleting the site queues one delete_prefix item.
		$deleted = wp_delete_site( $subsite_id );
		self::assertNotWPError( $deleted );

		$queued_item = QueueTable::nextRunnable();
		self::assertInstanceOf( QueueItem::class, $queued_item );
		self::assertSame( Operation::DeletePrefix, $queued_item->operation );
		self::assertSame( $site_prefix, $queued_item->s3Key );

		// Sender lists and deletes every key under the site prefix, leaving other sites intact.
		$run = Sender::processQueue();
		self::assertInstanceOf( RunResult::class, $run );
		self::assertSame( 1, $run->succeeded );
		self::assertSame( 2, $run->deletedObjects );
		self::assertArrayNotHasKey( $site_prefix . '2026/12/logo.png', $this->s3Bucket );
		self::assertArrayNotHasKey( $site_prefix . 'gravity_forms/1/upload.pdf', $this->s3Bucket );
		self::assertSame( 'untouched', $this->bucketObject( $other_key ) );
	}

	public function test_backfill_skips_backed_up_attachments_and_supports_stop_and_resume(): void {
		$subsite_id = self::factory()->blog->create();

		// Disable live enqueueing temporarily to simulate pre-existing attachments before rollout.
		add_filter(
			'pv/ms-offsite-backups/config',
			static fn ( array $config ): array => [ 'native_media_enabled' => false ] + $config
		);
		Config::reset();

		$ids = Multisite::withSite(
			$subsite_id,
			function () use ( $subsite_id ): array {
				$created = [];
				for ( $i = 1; $i <= 4; $i++ ) {
					$path      = $this->writeSiteUpload( $subsite_id, "2026/12/seed-{$i}.jpg", "img-{$i}" );
					$attach_id = wp_insert_attachment(
						[
							'post_title'     => "Seed {$i}",
							'post_mime_type' => 'image/jpeg',
							'post_status'    => 'inherit',
						],
						$path
					);
					self::assertGreaterThan( 0, $attach_id );
					$created[] = $attach_id;
				}

				// Mark attachment #2 as already backed up.
				update_post_meta( $created[1], 'backup_sent_at', time() - 3600 );

				return $created;
			}
		);

		remove_all_filters( 'pv/ms-offsite-backups/config' );
		add_filter( 'pv/ms-offsite-backups/config', [ Config::class, 'defaults' ], 0 );
		Config::reset();

		self::assertSame( 0, QueueTable::stats()->total );

		// Dry run counts the 3 unbacked-up attachments without inserting.
		$dry = NativeMedia::backfillSite( $subsite_id, batch_size: 2, dry_run: true );
		self::assertSame( 3, $dry['scanned'] );
		self::assertSame( 3, $dry['queued'] );
		self::assertSame( 0, QueueTable::stats()->total );

		// Resume after attachment #1 (skips #1 by cursor, skips #2 by meta -> queues #3 and #4).
		$partial = NativeMedia::backfillSite( $subsite_id, batch_size: 1, after_id: $ids[0] );
		self::assertSame( 2, $partial['scanned'] );
		self::assertSame( 2, $partial['queued'] );
		self::assertSame( $ids[3], $partial['last_id'] );

		// Full rerun from start queues #1 and safely skips #3 and #4 (already queued).
		$full = NativeMedia::backfillSite( $subsite_id, batch_size: 2 );
		self::assertSame( 3, $full['scanned'] );
		self::assertSame( 1, $full['queued'] );
		self::assertSame( 2, $full['skipped'] );
		self::assertSame( 3, QueueTable::stats()->queued );
	}

	public function test_stale_upload_completion_does_not_stamp_replaced_attachment(): void {
		$subsite_id = self::factory()->blog->create();

		$attachment_id = Multisite::withSite(
			$subsite_id,
			function () use ( $subsite_id ): int {
				$old_path = $this->writeSiteUpload( $subsite_id, '2026/12/v1.jpg', 'v1-bytes' );
				$id       = wp_insert_attachment(
					[
						'post_title'     => 'Versioned',
						'post_mime_type' => 'image/jpeg',
						'post_status'    => 'inherit',
					],
					$old_path
				);
				self::assertGreaterThan( 0, $id );

				return $id;
			}
		);

		$old_item = QueueTable::nextRunnable();
		self::assertInstanceOf( QueueItem::class, $old_item );

		// Simulate replacement changing _wp_attached_file while v1 was in flight.
		Multisite::withSite(
			$subsite_id,
			function () use ( $subsite_id, $attachment_id ): void {
				$new_path = $this->writeSiteUpload( $subsite_id, '2026/12/v2.jpg', 'v2-bytes' );
				update_attached_file( $attachment_id, $new_path );
			}
		);

		// Firing item_sent for the older v1 path must NOT stamp backup_sent_at.
		NativeMedia::onItemSent(
			$old_item,
			new \PV\MsOffsiteBackups\Sender\SendResult(
				operation: Operation::Put,
				s3Key: $old_item->s3Key,
				completedAt: time(),
				etag: 'v1-etag',
			)
		);

		$meta = Multisite::withSite(
			$subsite_id,
			static fn (): mixed => get_post_meta( $attachment_id, 'backup_sent_at', true )
		);
		self::assertSame( '', $meta );
	}

	public function test_downstream_module_integrates_purely_through_hooks(): void {
		$subsite_id = self::factory()->blog->create();
		$rel_path   = 'gravity_forms/7-abc/2026/12/application.pdf';
		$this->writeSiteUpload( $subsite_id, $rel_path, 'pdf-payload' );

		$confirmed = [];
		add_action(
			'pv/ms-offsite-backups/item_sent/gravity_forms',
			static function ( QueueItem $item, \PV\MsOffsiteBackups\Sender\SendResult $result ) use ( &$confirmed ): void {
				$confirmed[] = [
					'ref'       => $item->objectRef,
					'operation' => $item->operation->value,
					'key'       => $result->s3Key,
				];
			},
			10,
			2
		);

		try {
			$queued_id = apply_filters(
				'pv/ms-offsite-backups/queue_item',
				null,
				[
					'blog_id'       => $subsite_id,
					'relative_path' => $rel_path,
					'module'        => 'gravity_forms',
					'object_ref'    => 'entry:4201',
					'operation'     => 'put',
				]
			);
			self::assertIsInt( $queued_id );

			$run = apply_filters( 'pv/ms-offsite-backups/process_queue', null );
			self::assertInstanceOf( RunResult::class, $run );
			self::assertSame( 1, $run->succeeded );

			$expected_key = sprintf( 'wp-content/uploads/sites/%d/%s', $subsite_id, $rel_path );
			self::assertSame( 'pdf-payload', $this->bucketObject( $expected_key ) );
			self::assertSame(
				[
					[
						'ref'       => 'entry:4201',
						'operation' => 'put',
						'key'       => $expected_key,
					],
				],
				$confirmed
			);
		} finally {
			remove_all_actions( 'pv/ms-offsite-backups/item_sent/gravity_forms' );
		}
	}

	public function test_shared_attachment_file_is_not_deleted_from_s3_and_invalid_paths_are_skipped(): void {
		$subsite_id = self::factory()->blog->create();

		// URLs and paths outside uploads are rejected by relativePathFromAttachedFile().
		self::assertNull( NativeMedia::relativePathFromAttachedFile( 'https://cdn.example.com/photo.jpg' ) );
		self::assertNull( NativeMedia::relativePathFromAttachedFile( '/etc/passwd' ) );

		Multisite::withSite(
			$subsite_id,
			function () use ( $subsite_id ): void {
				$path = $this->writeSiteUpload( $subsite_id, '2026/12/shared.jpg', 'shared-bytes' );
				$a1   = wp_insert_attachment(
					[
						'post_title'     => 'Shared 1',
						'post_mime_type' => 'image/jpeg',
						'post_status'    => 'inherit',
					],
					$path
				);
				$a2   = wp_insert_attachment(
					[
						'post_title'     => 'Shared 2',
						'post_mime_type' => 'image/jpeg',
						'post_status'    => 'inherit',
					],
					$path
				);
				self::assertGreaterThan( 0, $a1 );
				self::assertGreaterThan( 0, $a2 );

				Sender::processQueue();
				$expected_key = sprintf( 'wp-content/uploads/sites/%d/2026/12/shared.jpg', $subsite_id );
				self::assertSame( 'shared-bytes', $this->bucketObject( $expected_key ) );

				// Deleting only the first attachment must NOT queue an S3 delete because $a2 still references the file.
				wp_delete_attachment( $a1, true );
				self::assertSame( 0, QueueTable::stats()->total );
			}
		);
	}

	private function installInMemoryS3(): void {
		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ): S3Response {
				unset( $pre );
				$parsed = wp_parse_url( $request->url );
				$path   = is_array( $parsed ) && isset( $parsed['path'] ) ? ltrim( rawurldecode( $parsed['path'] ), '/' ) : '';
				$query  = [];
				if ( is_array( $parsed ) && isset( $parsed['query'] ) ) {
					parse_str( $parsed['query'], $query );
				}

				if ( 'PUT' === $request->method ) {
					$this->s3Bucket[ $path ] = $request->body;

					return new S3Response( 200, [ 'etag' => '"' . md5( $request->body ) . '"' ], '' );
				}

				if ( 'DELETE' === $request->method ) {
					unset( $this->s3Bucket[ $path ] );

					return new S3Response( 204, [], '' );
				}

				if ( 'GET' === $request->method && '2' === ( $query['list-type'] ?? '' ) ) {
					$prefix = is_string( $query['prefix'] ?? null ) ? $query['prefix'] : '';
					$items  = '';

					foreach ( array_keys( $this->s3Bucket ) as $key ) {
						if ( str_starts_with( $key, $prefix ) ) {
							$items .= '<Contents><Key>' . htmlspecialchars( $key, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</Key></Contents>';
						}
					}

					return new S3Response(
						200,
						[],
						"<?xml version=\"1.0\" encoding=\"UTF-8\"?><ListBucketResult><IsTruncated>false</IsTruncated>{$items}</ListBucketResult>"
					);
				}

				if ( 'POST' === $request->method && array_key_exists( 'delete', $query ) ) {
					$xml = simplexml_load_string( $request->body );
					if ( $xml instanceof \SimpleXMLElement ) {
						foreach ( $xml->Object as $obj ) {
							unset( $this->s3Bucket[ (string) $obj->Key ] );
						}
					}

					return new S3Response( 200, [], '<?xml version="1.0" encoding="UTF-8"?><DeleteResult></DeleteResult>' );
				}

				return new S3Response( 400, [], '<Error><Code>InvalidRequest</Code><Message>Unexpected mock request</Message></Error>' );
			},
			10,
			2
		);
	}

	private function bucketObject( string $key ): ?string {
		return $this->s3Bucket[ $key ] ?? null;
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

<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Cli;

use PV\MsOffsiteBackups\Config;
use PV\MsOffsiteBackups\Modules\NativeMedia;
use PV\MsOffsiteBackups\Multisite;
use PV\MsOffsiteBackups\Queue\Operation;
use PV\MsOffsiteBackups\Queue\QueueApi;
use PV\MsOffsiteBackups\Queue\QueueItem;
use PV\MsOffsiteBackups\Queue\QueueStatus;
use PV\MsOffsiteBackups\Queue\QueueTable;
use PV\MsOffsiteBackups\Schema;
use PV\MsOffsiteBackups\Sender\Sender;
use WP_CLI;
use WP_Error;

use function WP_CLI\Utils\format_items;
use function WP_CLI\Utils\get_flag_value;

/**
 * Manage the network-wide offsite media backup queue and S3 sender.
 */
final class BackupCommand {

	/** Detect the read-only invocation before WordPress runs init. */
	public static function isSiteStatusRequest(): bool {
		$runner = WP_CLI::get_runner();

		if ( ! $runner instanceof WP_CLI\Runner || [ 'pv-ms-offsite-backups', 'status' ] !== $runner->arguments ) {
			return false;
		}

		// WP-CLI merges per-command YAML defaults into the arguments after init.
		$defaults = $runner->extra_config['pv-ms-offsite-backups status'] ?? [];

		return array_key_exists( 'site', $runner->assoc_args )
			|| ( is_array( $defaults ) && array_key_exists( 'site', $defaults ) );
	}

	/**
	 * Displays network queue depth, oldest item age, failed count, and cron state.
	 *
	 * ## OPTIONS
	 *
	 * [--site[=<blog-id>]]
	 * : Inspect one exact blog ID across all networks, including removed sites.
	 *
	 * [--by-module]
	 * : Show a per-module breakdown instead of the overall summary.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp pv-ms-offsite-backups status
	 *     wp pv-ms-offsite-backups status --by-module
	 *     wp pv-ms-offsite-backups status --format=json
	 *     wp pv-ms-offsite-backups status --site=12 --format=json
	 *
	 * @param list<string>               $args
	 * @param array<string, bool|string> $assoc_args
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );

		$format = $this->stringFlag( $assoc_args, 'format', 'table' );
		if ( array_key_exists( 'site', $assoc_args ) ) {
			$this->siteStatus( $assoc_args['site'], $format );

			return;
		}

		$stats = QueueTable::stats();

		if ( (bool) get_flag_value( $assoc_args, 'by-module', false ) ) {
			$rows = [];

			foreach ( $stats->byModule as $module => $counts ) {
				$rows[] = [
					'module'     => $module,
					'queued'     => $counts['queued'],
					'processing' => $counts['processing'],
					'failed'     => $counts['failed'],
					'total'      => $counts['queued'] + $counts['processing'] + $counts['failed'],
				];
			}

			if ( [] === $rows && 'table' === $format ) {
				WP_CLI::log( 'The backup queue is empty.' );

				return;
			}

			format_items( $format, $rows, [ 'module', 'queued', 'processing', 'failed', 'total' ] );

			return;
		}

		if ( 'json' === $format ) {
			$encoded = wp_json_encode( $stats->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			WP_CLI::line( is_string( $encoded ) ? $encoded : '{}' );

			return;
		}

		$rows = [
			[ 'metric' => 'queued', 'value' => (string) $stats->queued ],
			[ 'metric' => 'processing', 'value' => (string) $stats->processing ],
			[ 'metric' => 'stale_leases', 'value' => (string) $stats->staleLeases ],
			[ 'metric' => 'failed', 'value' => (string) $stats->failed ],
			[ 'metric' => 'total', 'value' => (string) $stats->total ],
			[ 'metric' => 'oldest_item_gmt', 'value' => $stats->oldestItemGmt ?? 'none' ],
			[ 'metric' => 'oldest_item_age', 'value' => $this->formatAge( $stats->oldestItemAgeSeconds ) ],
			[ 'metric' => 'op_put', 'value' => (string) ( $stats->byOperation['put'] ?? 0 ) ],
			[ 'metric' => 'op_delete', 'value' => (string) ( $stats->byOperation['delete'] ?? 0 ) ],
			[ 'metric' => 'op_delete_prefix', 'value' => (string) ( $stats->byOperation['delete_prefix'] ?? 0 ) ],
			[ 'metric' => 'next_cron_gmt', 'value' => $stats->nextCronGmt ?? 'unscheduled' ],
		];

		format_items( $format, $rows, [ 'metric', 'value' ] );
	}

	/**
	 * Scoped reads never fall back to global status or substitute zeroes for errors.
	 */
	private function siteStatus( mixed $site, string $format ): void {
		$stats = QueueApi::filterGetSiteStatus( null, $site );
		if ( $stats instanceof WP_Error ) {
			if ( 'json' !== $format ) {
				WP_CLI::error( $stats->get_error_message() );
			}

			WP_CLI::line( (string) wp_json_encode( [
				'available' => false,
				'blog_id'   => $stats->get_error_data(),
				'error'     => [
					'code'    => $stats->get_error_code(),
					'message' => $stats->get_error_message(),
				],
			] ) );
			WP_CLI::halt( 1 );
		}

		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

			return;
		}

		if ( [] === $stats['groups'] && 'table' === $format ) {
			WP_CLI::log( 'The site backup queue is empty.' );

			return;
		}

		format_items( $format, $stats['groups'], [ 'module', 'operation', 'queued', 'processing', 'stale_leases', 'failed', 'total', 'oldest_pending_gmt' ] );
	}

	/**
	 * Lists items currently in the backup queue (useful for inspecting parked deletes).
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Filter by queue status (queued, processing, failed).
	 *
	 * [--operation=<operation>]
	 * : Filter by operation (put, delete, delete_prefix).
	 *
	 * [--module=<module>]
	 * : Filter by module name.
	 *
	 * [--site=<blog_id>]
	 * : Filter by site ID.
	 *
	 * [--limit=<number>]
	 * : Maximum rows to display.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp pv-ms-offsite-backups list --status=queued --operation=delete
	 *     wp pv-ms-offsite-backups list --operation=delete_prefix
	 *
	 * @subcommand list
	 *
	 * @param list<string>               $args
	 * @param array<string, bool|string> $assoc_args
	 */
	public function list_items( array $args, array $assoc_args ): void {
		unset( $args );

		$status_flag = get_flag_value( $assoc_args, 'status', null );
		$op_flag     = get_flag_value( $assoc_args, 'operation', null );
		$module_flag = get_flag_value( $assoc_args, 'module', null );
		$limit       = $this->parsePositiveIntFlag( $assoc_args, 'limit', 50 );
		$blog_id     = $this->parseOptionalPositiveIntFlag( $assoc_args, 'site' );
		$format      = $this->stringFlag( $assoc_args, 'format', 'table' );

		if ( null === $limit ) {
			return;
		}

		if ( false === $blog_id ) {
			return;
		}

		$status = null;
		if ( is_string( $status_flag ) && '' !== trim( $status_flag ) ) {
			$status = QueueStatus::tryFrom( strtolower( trim( $status_flag ) ) );
			if ( ! $status instanceof QueueStatus ) {
				WP_CLI::error( 'Invalid --status value. Expected queued, processing, or failed.' );

				return;
			}
		}

		$operation = null;
		if ( is_string( $op_flag ) && '' !== trim( $op_flag ) ) {
			$operation = Operation::fromMixed( $op_flag );
			if ( ! $operation instanceof Operation ) {
				WP_CLI::error( 'Invalid --operation value. Expected put, delete, or delete_prefix.' );

				return;
			}
		}

		$module = is_string( $module_flag ) && '' !== trim( $module_flag ) ? trim( $module_flag ) : null;
		$items  = QueueTable::listItems( $status, $operation, $limit, $module, $blog_id );

		if ( [] === $items && 'table' === $format ) {
			WP_CLI::log( 'No matching items in the backup queue.' );

			return;
		}

		$rows = array_map(
			static fn ( QueueItem $item ): array => [
				'id'                 => $item->id,
				'blog_id'            => $item->blogId,
				'status'             => $item->status->value,
				'operation'          => $item->operation->value,
				'module'             => $item->module,
				'object_ref'         => $item->objectRef,
				's3_key'             => $item->s3Key,
				'attempts'           => $item->attempts,
				'last_error_code'    => $item->lastErrorCode,
				'updated_gmt'        => $item->updatedGmt,
			],
			$items
		);

		format_items(
			$format,
			$rows,
			[ 'id', 'blog_id', 'status', 'operation', 'module', 'object_ref', 's3_key', 'attempts', 'last_error_code', 'updated_gmt' ]
		);
	}

	/**
	 * Queues attachments without `backup_sent_at` meta, per site or per network.
	 *
	 * Safe to stop and rerun: skips attachments that already have the confirmation
	 * meta and deduplicates attachments already queued. Archived sites are
	 * included when running with `--network`.
	 *
	 * ## OPTIONS
	 *
	 * [--network]
	 * : Backfill every non-deleted site in the multisite network (archived sites included).
	 *
	 * [--site=<blog_id>]
	 * : Backfill a specific site ID. Defaults to the current site when neither --site nor --network is given.
	 *
	 * [--batch-size=<number>]
	 * : Attachments queried and inserted per batch.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--after-id=<attachment_id>]
	 * : Resume a single-site backfill after this attachment post ID.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--dry-run]
	 * : Count matching attachments without inserting into the queue.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pv-ms-offsite-backups backfill --network
	 *     wp pv-ms-offsite-backups backfill --site=42 --batch-size=1000
	 *     wp pv-ms-offsite-backups backfill --site=42 --after-id=12500
	 *     wp pv-ms-offsite-backups backfill --network --dry-run
	 *
	 * @param list<string>               $args
	 * @param array<string, bool|string> $assoc_args
	 */
	public function backfill( array $args, array $assoc_args ): void {
		unset( $args );

		$network    = (bool) get_flag_value( $assoc_args, 'network', false );
		$site_id    = $this->parseOptionalPositiveIntFlag( $assoc_args, 'site' );
		$batch_size = $this->parsePositiveIntFlag( $assoc_args, 'batch-size', 500 );
		$after_id   = $this->parseNonNegativeIntFlag( $assoc_args, 'after-id', 0 );
		$dry_run    = (bool) get_flag_value( $assoc_args, 'dry-run', false );

		if ( false === $site_id || null === $batch_size || null === $after_id ) {
			return;
		}

		if ( $network && null !== $site_id ) {
			WP_CLI::error( 'Pass either --network or --site, not both.' );

			return;
		}

		if ( $network && $after_id > 0 ) {
			WP_CLI::error( '--after-id can only be used for a single-site backfill.' );

			return;
		}

		if ( ! Config::get()->nativeMediaEnabled ) {
			WP_CLI::warning( 'native_media_enabled is false in config; queued attachments will still send, but live hooks are disabled.' );
		}

		$sites_scanned = 0;
		$total_scanned = 0;
		$total_queued  = 0;
		$total_skipped = 0;
		$total_errors  = 0;

		if ( $network ) {
			$site_ids = Multisite::iterateSiteIds();
		} else {
			$target_site = $site_id ?? get_current_blog_id();

			if ( ! Multisite::siteExists( $target_site ) ) {
				WP_CLI::error( sprintf( 'Site %d does not exist.', $target_site ) );

				return;
			}

			$site_ids = [ $target_site ];
		}

		foreach ( $site_ids as $blog_id ) {
			$sites_scanned++;

			$site_result = NativeMedia::backfillSite(
				blog_id: $blog_id,
				batch_size: $batch_size,
				after_id: $network ? 0 : $after_id,
				dry_run: $dry_run,
				on_batch: static function ( array $progress ) use ( $dry_run ): void {
					WP_CLI::debug(
						sprintf(
							'Site %d batch: scanned=%d %s=%d skipped=%d last_id=%d',
							$progress['blog_id'],
							$progress['scanned'],
							$dry_run ? 'would_queue' : 'queued',
							$progress['queued'],
							$progress['skipped'],
							$progress['last_id']
						)
					);
				},
			);

			$total_scanned += $site_result['scanned'];
			$total_queued  += $site_result['queued'];
			$total_skipped += $site_result['skipped'];
			$total_errors  += $site_result['errors'];

			if ( $site_result['scanned'] > 0 ) {
				WP_CLI::log(
					sprintf(
						'Site %d: scanned=%d %s=%d skipped=%d errors=%d last_id=%d',
						$blog_id,
						$site_result['scanned'],
						$dry_run ? 'would_queue' : 'queued',
						$site_result['queued'],
						$site_result['skipped'],
						$site_result['errors'],
						$site_result['last_id']
					)
				);
			}
		}

		WP_CLI::success(
			sprintf(
				'%s complete across %d site(s): scanned=%d %s=%d skipped=%d errors=%d.',
				$dry_run ? 'Dry-run backfill' : 'Backfill',
				$sites_scanned,
				$total_scanned,
				$dry_run ? 'would_queue' : 'queued',
				$total_queued,
				$total_skipped,
				$total_errors
			)
		);
	}

	/**
	 * Processes queued items and sends them to S3.
	 *
	 * ## OPTIONS
	 *
	 * [--batch-size=<number>]
	 * : Maximum items to process in this run (0 for unlimited). Defaults to configured batch_size.
	 *
	 * [--time-budget=<seconds>]
	 * : Maximum seconds for this run (0 for unlimited). Defaults to configured time_budget_seconds.
	 *
	 * [--allow-mass-delete]
	 * : Override the per-run delete safety cap (default 500) for planned cleanups or large site deletions.
	 *
	 * [--module=<module>]
	 * : Process only items belonging to one module.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp pv-ms-offsite-backups process
	 *     wp pv-ms-offsite-backups process --batch-size=500 --time-budget=0
	 *     wp pv-ms-offsite-backups process --allow-mass-delete
	 *
	 * @param list<string>               $args
	 * @param array<string, bool|string> $assoc_args
	 */
	public function process( array $args, array $assoc_args ): void {
		unset( $args );

		$options = [
			'allow_mass_delete' => (bool) get_flag_value( $assoc_args, 'allow-mass-delete', false ),
		];

		$batch_flag = get_flag_value( $assoc_args, 'batch-size', null );
		if ( null !== $batch_flag ) {
			if ( is_int( $batch_flag ) && $batch_flag >= 0 ) {
				$options['batch_size'] = $batch_flag;
			} elseif ( is_string( $batch_flag ) && 1 === preg_match( '/^\d+$/', trim( $batch_flag ) ) ) {
				$options['batch_size'] = (int) trim( $batch_flag );
			} else {
				WP_CLI::error( '--batch-size must be a non-negative integer.' );

				return;
			}
		}

		$budget_flag = get_flag_value( $assoc_args, 'time-budget', null );
		if ( null !== $budget_flag ) {
			if ( ( is_int( $budget_flag ) || is_float( $budget_flag ) ) && (float) $budget_flag >= 0.0 ) {
				$options['time_budget_seconds'] = (float) $budget_flag;
			} elseif ( is_string( $budget_flag ) && is_numeric( trim( $budget_flag ) ) && (float) trim( $budget_flag ) >= 0.0 ) {
				$options['time_budget_seconds'] = (float) trim( $budget_flag );
			} else {
				WP_CLI::error( '--time-budget must be a non-negative number.' );

				return;
			}
		}

		$module_flag = get_flag_value( $assoc_args, 'module', null );
		if ( is_string( $module_flag ) && '' !== trim( $module_flag ) ) {
			$options['module'] = trim( $module_flag );
		}

		$result = Sender::processQueue( $options );

		if ( $result instanceof WP_Error ) {
			WP_CLI::error( $result->get_error_message() );

			return;
		}

		$format = $this->stringFlag( $assoc_args, 'format', 'table' );

		if ( 'json' === $format ) {
			$encoded = wp_json_encode( $result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			WP_CLI::line( is_string( $encoded ) ? $encoded : '{}' );
		} else {
			$rows = [];
			foreach ( $result->toArray() as $metric => $value ) {
				$rows[] = [
					'metric' => $metric,
					'value'  => is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value,
				];
			}
			format_items( $format, $rows, [ 'metric', 'value' ] );
		}

		if ( $result->stoppedByDeleteCap ) {
			WP_CLI::warning( 'Deletes paused by safety cap (PUT backups continued). Inspect with `wp pv-ms-offsite-backups list --operation=delete` and re-run with --allow-mass-delete if intentional.' );
		}

		if ( $result->stoppedByCircuitBreaker ) {
			WP_CLI::warning( 'Run stopped early by the systemic-failure circuit breaker. Verify S3 credentials, bucket access, and network connectivity.' );
		}
	}

	/**
	 * Requeues exhausted (`failed`) items back to `queued` with attempts reset to 0.
	 *
	 * ## OPTIONS
	 *
	 * [--id=<id>]
	 * : Requeue a specific failed queue item ID.
	 *
	 * [--module=<module>]
	 * : Requeue all failed items owned by one module.
	 *
	 * [--site=<blog_id>]
	 * : Requeue all failed items for one site ID.
	 *
	 * [--all]
	 * : Requeue every failed item across the network.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pv-ms-offsite-backups requeue --id=42
	 *     wp pv-ms-offsite-backups requeue --module=native_media
	 *     wp pv-ms-offsite-backups requeue --all
	 *
	 * @param list<string>               $args
	 * @param array<string, bool|string> $assoc_args
	 */
	public function requeue( array $args, array $assoc_args ): void {
		unset( $args );

		$id          = $this->parseOptionalPositiveIntFlag( $assoc_args, 'id' );
		$blog_id     = $this->parseOptionalPositiveIntFlag( $assoc_args, 'site' );
		$module_flag = get_flag_value( $assoc_args, 'module', null );
		$all         = (bool) get_flag_value( $assoc_args, 'all', false );

		if ( false === $id || false === $blog_id ) {
			return;
		}

		$module = is_string( $module_flag ) && '' !== trim( $module_flag ) ? trim( $module_flag ) : null;

		if ( null === $id && null === $module && null === $blog_id && ! $all ) {
			WP_CLI::error( 'Specify --id, --module, --site, or --all.' );

			return;
		}

		$count = QueueTable::requeueFailed( $id, $module, $blog_id );

		if ( $count instanceof WP_Error ) {
			WP_CLI::error( $count->get_error_message() );

			return;
		}

		WP_CLI::success( sprintf( 'Requeued %d failed item(s).', $count ) );
	}

	/**
	 * Lists exhausted (`failed`) items and their error details for inspection.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : Maximum rows to display.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--module=<module>]
	 * : Filter by module name.
	 *
	 * [--site=<blog_id>]
	 * : Filter by site ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp pv-ms-offsite-backups failed
	 *     wp pv-ms-offsite-backups failed --limit=100 --format=json
	 *
	 * @param list<string>               $args
	 * @param array<string, bool|string> $assoc_args
	 */
	public function failed( array $args, array $assoc_args ): void {
		unset( $args );

		$limit       = $this->parsePositiveIntFlag( $assoc_args, 'limit', 50 );
		$blog_id     = $this->parseOptionalPositiveIntFlag( $assoc_args, 'site' );
		$module_flag = get_flag_value( $assoc_args, 'module', null );
		$format      = $this->stringFlag( $assoc_args, 'format', 'table' );

		if ( null === $limit || false === $blog_id ) {
			return;
		}

		$module = is_string( $module_flag ) && '' !== trim( $module_flag ) ? trim( $module_flag ) : null;
		$items  = QueueTable::listFailed( $limit, $module, $blog_id );

		if ( [] === $items && 'table' === $format ) {
			WP_CLI::log( 'No failed items in the backup queue.' );

			return;
		}

		$rows = array_map(
			static fn ( QueueItem $item ): array => [
				'id'                 => $item->id,
				'blog_id'            => $item->blogId,
				'operation'          => $item->operation->value,
				'module'             => $item->module,
				'object_ref'         => $item->objectRef,
				's3_key'             => $item->s3Key,
				'attempts'           => $item->attempts,
				'last_error_code'    => $item->lastErrorCode,
				'last_error_message' => $item->lastErrorMessage,
				'updated_gmt'        => $item->updatedGmt,
			],
			$items
		);

		format_items(
			$format,
			$rows,
			[ 'id', 'blog_id', 'operation', 'module', 'object_ref', 's3_key', 'attempts', 'last_error_code', 'last_error_message', 'updated_gmt' ]
		);
	}

	/**
	 * Creates or upgrades the network-wide backup queue table.
	 *
	 * Useful for Composer and mu-plugin deployments where WordPress does not run
	 * the plugin activation hook.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pv-ms-offsite-backups create-table
	 *
	 * @subcommand create-table
	 *
	 * @param list<string>               $args
	 * @param array<string, bool|string> $assoc_args
	 */
	public function create_table( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );

		if ( ! Schema::createTables() ) {
			WP_CLI::error( 'Could not create or verify the backup queue table.' );

			return;
		}

		WP_CLI::success( sprintf( 'Backup queue table %s is ready (schema v%d).', Schema::queueTable(), Schema::VERSION ) );
	}

	/**
	 * @param array<string, bool|string> $assoc_args
	 */
	private function stringFlag( array $assoc_args, string $key, string $default ): string {
		$value = get_flag_value( $assoc_args, $key, $default );

		return is_string( $value ) && '' !== trim( $value ) ? trim( $value ) : $default;
	}

	/**
	 * Parses a required positive integer flag, exiting via WP_CLI::error() on invalid input.
	 *
	 * @param array<string, bool|string> $assoc_args
	 */
	private function parsePositiveIntFlag( array $assoc_args, string $key, int $default ): ?int {
		$raw = get_flag_value( $assoc_args, $key, null );

		if ( null === $raw ) {
			return $default;
		}

		if ( is_int( $raw ) && $raw > 0 ) {
			return $raw;
		}

		if ( is_string( $raw ) && 1 === preg_match( '/^[1-9]\d*$/', trim( $raw ) ) ) {
			return (int) trim( $raw );
		}

		WP_CLI::error( sprintf( '--%s must be a positive integer.', $key ) );

		return null;
	}

	/**
	 * Parses a non-negative integer flag, exiting via WP_CLI::error() on invalid input.
	 *
	 * @param array<string, bool|string> $assoc_args
	 */
	private function parseNonNegativeIntFlag( array $assoc_args, string $key, int $default ): ?int {
		$raw = get_flag_value( $assoc_args, $key, null );

		if ( null === $raw ) {
			return $default;
		}

		if ( is_int( $raw ) && $raw >= 0 ) {
			return $raw;
		}

		if ( is_string( $raw ) && 1 === preg_match( '/^\d+$/', trim( $raw ) ) ) {
			return (int) trim( $raw );
		}

		WP_CLI::error( sprintf( '--%s must be a non-negative integer.', $key ) );

		return null;
	}

	/**
	 * Parses an optional positive integer flag. Returns null when omitted, int
	 * when valid, or false after reporting a WP_CLI::error().
	 *
	 * @param array<string, bool|string> $assoc_args
	 */
	private function parseOptionalPositiveIntFlag( array $assoc_args, string $key ): int|false|null {
		$raw = get_flag_value( $assoc_args, $key, null );

		if ( null === $raw ) {
			return null;
		}

		if ( is_int( $raw ) && $raw > 0 ) {
			return $raw;
		}

		if ( is_string( $raw ) && 1 === preg_match( '/^[1-9]\d*$/', trim( $raw ) ) ) {
			return (int) trim( $raw );
		}

		WP_CLI::error( sprintf( '--%s must be a positive integer.', $key ) );

		return false;
	}

	private function formatAge( ?int $seconds ): string {
		if ( null === $seconds ) {
			return 'none';
		}

		if ( $seconds < 60 ) {
			return sprintf( '%ds', $seconds );
		}

		$days    = intdiv( $seconds, 86400 );
		$rem     = $seconds % 86400;
		$hours   = intdiv( $rem, 3600 );
		$minutes = intdiv( $rem % 3600, 60 );
		$secs    = $rem % 60;

		$parts = [];
		if ( $days > 0 ) {
			$parts[] = $days . 'd';
		}
		if ( $hours > 0 ) {
			$parts[] = $hours . 'h';
		}
		if ( $minutes > 0 ) {
			$parts[] = $minutes . 'm';
		}
		if ( [] === $parts || ( 0 === $days && $secs > 0 ) ) {
			$parts[] = $secs . 's';
		}

		return implode( ' ', $parts );
	}
}

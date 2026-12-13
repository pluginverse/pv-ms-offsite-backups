<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Tests;

use PV\MsOffsiteBackups\Config;
use PV\MsOffsiteBackups\Cron;
use PV\MsOffsiteBackups\Multisite;
use PV\MsOffsiteBackups\Schema;
use WP_UnitTestCase;

final class SchemaAndCronTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		Config::reset();
		Schema::createTables();
		Cron::deactivate();
	}

	public function tear_down(): void {
		remove_all_filters( 'pv/ms-offsite-backups/config' );
		add_filter( 'pv/ms-offsite-backups/config', [ Config::class, 'defaults' ], 0 );
		Config::reset();
		Schema::createTables();
		Cron::deactivate();

		parent::tear_down();
	}

	public function test_queue_table_uses_base_prefix_and_records_schema_version(): void {
		$wpdb = Schema::db();

		self::assertTrue( is_multisite() );
		self::assertSame( $wpdb->base_prefix . 'pv_ms_offsite_backup_queue', Schema::queueTable() );
		self::assertTrue( Schema::tableExists( Schema::queueTable() ) );
		self::assertSame( Schema::VERSION, filter_var( get_site_option( Schema::VERSION_OPTION ), FILTER_VALIDATE_INT ) );
	}

	public function test_create_tables_filter_returns_true(): void {
		$created = apply_filters( 'pv/ms-offsite-backups/create_tables', false );

		self::assertTrue( $created );
	}

	public function test_cron_schedules_only_on_main_site(): void {
		$subsite_id = self::factory()->blog->create();

		Multisite::withSite(
			$subsite_id,
			static function (): void {
				Cron::maybeSchedule();
				self::assertFalse( wp_next_scheduled( Cron::HOOK ) );
			}
		);

		Multisite::withMainSite(
			static function (): void {
				Cron::maybeSchedule();
				self::assertIsInt( wp_next_scheduled( Cron::HOOK ) );
			}
		);

		self::assertNotNull( Cron::nextScheduledGmt() );
	}

	public function test_cron_respects_cron_enabled_false(): void {
		Multisite::withMainSite(
			static function (): void {
				Cron::maybeSchedule();
				self::assertIsInt( wp_next_scheduled( Cron::HOOK ) );
			}
		);

		add_filter(
			'pv/ms-offsite-backups/config',
			static fn ( array $config ): array => [ 'cron_enabled' => false ] + $config
		);
		Config::reset();

		Multisite::withMainSite(
			static function (): void {
				Cron::maybeSchedule();
				self::assertFalse( wp_next_scheduled( Cron::HOOK ) );
			}
		);
	}

	public function test_cron_reschedules_when_schedule_changes(): void {
		Multisite::withMainSite(
			static function (): void {
				Cron::maybeSchedule();
				self::assertSame( 'hourly', wp_get_schedule( Cron::HOOK ) );
			}
		);

		add_filter(
			'pv/ms-offsite-backups/config',
			static fn ( array $config ): array => [ 'cron_schedule' => 'twicedaily' ] + $config
		);
		Config::reset();

		Multisite::withMainSite(
			static function (): void {
				Cron::maybeSchedule();
				self::assertSame( 'twicedaily', wp_get_schedule( Cron::HOOK ) );
			}
		);
	}

	public function test_activate_deactivate_and_uninstall_clean_up_network_state(): void {
		Cron::activate();
		self::assertNotNull( Cron::nextScheduledGmt() );

		Cron::deactivate();
		self::assertNull( Cron::nextScheduledGmt() );

		Cron::activate();

		// Drop and re-create the real network table, not a temporary copy.
		remove_filter( 'query', [ $this, '_create_temporary_tables' ] );
		remove_filter( 'query', [ $this, '_drop_temporary_tables' ] );

		try {
			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', plugin_basename( PV_MS_OFFSITE_BACKUPS_FILE ) );
			}

			require __DIR__ . '/../uninstall.php';

			self::assertFalse( Schema::tableExists( Schema::queueTable() ) );
			self::assertFalse( get_site_option( Schema::VERSION_OPTION ) );
			self::assertNull( Cron::nextScheduledGmt() );
		} finally {
			Schema::createTables();
			self::commit_transaction();
		}

		self::assertTrue( Schema::tableExists( Schema::queueTable() ) );
	}
}

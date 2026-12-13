<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups;

use LogicException;
use wpdb;

/**
 * Network-wide database schema for the shared backup queue.
 *
 * The queue table lives under `$wpdb->base_prefix` so every site in a multisite
 * network shares one queue. `s3_key` uses binary collation (`utf8mb4_bin`) so
 * SQL comparisons are case- and accent-sensitive (matching S3) while staying
 * compatible with both MySQL/MariaDB and SQLite (WordPress Playground).
 * `queued_dedupe_key` enforces atomic deduplication for `queued` rows while
 * permitting `processing` or `failed` rows to coexist (NULL in MySQL UNIQUE).
 *
 * `uninstall.php` loads only this file without the autoloader, so `uninstall()`
 * must not reference any other plugin class.
 */
final class Schema {

	/**
	 * Bump when the table schema changes so dbDelta() runs once per network.
	 */
	public const int VERSION = 3;

	public const string VERSION_OPTION = 'pv_ms_offsite_backups_schema_version';

	private const string CRON_HOOK = 'pv/ms-offsite-backups/process_queue';

	/**
	 * Columns required before recording VERSION_OPTION as current.
	 */
	private const array REQUIRED_COLUMNS = [
		'id',
		'blog_id',
		'operation',
		'module',
		'object_ref',
		'relative_path',
		's3_key',
		'queued_dedupe_key',
		'status',
		'attempts',
		'last_error_code',
		'last_error_message',
		'lease_token',
		'lease_until_gmt',
		'created_gmt',
		'updated_gmt',
	];

	private static bool $attemptedThisRequest = false;

	public static function queueTable(): string {
		$wpdb = self::db();

		return $wpdb->base_prefix . 'pv_ms_offsite_backup_queue';
	}

	/**
	 * Runs on `init` at priority 0. Creates or upgrades the network table only
	 * when the stored schema version differs.
	 */
	public static function maybeCreateTables(): void {
		if ( self::$attemptedThisRequest ) {
			return;
		}

		if ( self::VERSION === filter_var( get_site_option( self::VERSION_OPTION ), FILTER_VALIDATE_INT ) ) {
			return;
		}

		self::$attemptedThisRequest = true;
		self::createTables();
	}

	/**
	 * Resets the per-request creation guard (used in tests).
	 */
	public static function resetRequestGuard(): void {
		self::$attemptedThisRequest = false;
	}

	/**
	 * Creates or upgrades the network-wide queue table with dbDelta() and records
	 * the schema version only after every required column is verified present.
	 */
	public static function createTables(): bool {
		$wpdb = self::db();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::queueTable();
		$collate = $wpdb->get_charset_collate();

		// dbDelta() rules: one column per line, two spaces after PRIMARY KEY, named keys.
		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL auto_increment,
  blog_id bigint(20) unsigned NOT NULL,
  operation varchar(20) NOT NULL,
  module varchar(64) NOT NULL,
  object_ref varchar(191) NOT NULL default '',
  relative_path varchar(1024) NOT NULL,
  s3_key varchar(1024) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  queued_dedupe_key char(64) default NULL,
  status varchar(20) NOT NULL default 'queued',
  attempts int(10) unsigned NOT NULL default '0',
  last_error_code varchar(100) NOT NULL default '',
  last_error_message text NOT NULL,
  lease_token varchar(64) NOT NULL default '',
  lease_until_gmt datetime default NULL,
  created_gmt datetime NOT NULL,
  updated_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY queued_dedupe_key (queued_dedupe_key),
  KEY status_id (status,id),
  KEY status_lease (status,lease_until_gmt),
  KEY blog_op_key (blog_id,operation,s3_key(191)),
  KEY blog_key_status (blog_id,s3_key(191),status),
  KEY module_status (module,status),
  KEY created_gmt (created_gmt)
) {$collate};"
		);

		if ( ! self::schemaIsComplete( $table ) ) {
			if ( class_exists( Logger::class ) ) {
				Logger::error( 'Could not create or verify the offsite backup queue table schema.', [ 'error' => $wpdb->last_error ] );
			}

			return false;
		}

		update_site_option( self::VERSION_OPTION, self::VERSION );

		return true;
	}

	/**
	 * Drops the network-wide queue table, deletes the schema site option, and
	 * clears the cron event on the main site. Called from `uninstall.php`.
	 */
	public static function uninstall(): void {
		$wpdb = self::db();
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::queueTable() ) ?? '' );

		delete_site_option( self::VERSION_OPTION );

		if ( ! is_multisite() ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );

			return;
		}

		$main_site_id = get_main_site_id();
		$switched     = get_current_blog_id() !== $main_site_id;

		if ( $switched ) {
			switch_to_blog( $main_site_id );
		}

		try {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Selecting from the table works for temporary tables too (used by WordPress
	 * PHPUnit test transactions), which `SHOW TABLES` does not list.
	 */
	public static function tableExists( string $table ): bool {
		$wpdb = self::db();

		$suppressed = $wpdb->suppress_errors();
		$wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $table ) );
		$failed = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );

		return ! $failed;
	}

	/**
	 * Verifies that the queue table exists and contains every required column.
	 */
	public static function schemaIsComplete( string $table ): bool {
		$wpdb = self::db();

		$suppressed = $wpdb->suppress_errors();
		$columns    = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		$failed     = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );

		if ( $failed ) {
			return false;
		}

		return [] === array_diff( self::REQUIRED_COLUMNS, $columns );
	}

	/**
	 * The WordPress database connection, typed.
	 */
	public static function db(): wpdb {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( ! $wpdb instanceof wpdb ) {
			throw new LogicException( 'The WordPress database connection is not loaded.' );
		}

		return $wpdb;
	}
}

<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Tests;

use WP_UnitTestCase;

/** Exercise WP-CLI's real option parser, YAML merge, bootstrap order and exit status in wp-env. */
final class CliStatusTest extends WP_UnitTestCase {

	/** @return array<string, array{string, string, ?int, ?string}> */
	public static function scopes(): array {
		return [
			'global'        => [ '', '', null, null ],
			'bare flag'     => [ '--site', '', null, 'invalid_blog_id' ],
			'invalid scope' => [ '--site=012', '', null, 'invalid_blog_id' ],
			'argv'          => [ '--site=12', '', 12, 'queue_schema_unavailable' ],
			'YAML only'     => [ '', '123', 123, 'queue_schema_unavailable' ],
			'argv wins'     => [ '--site=12', '123', 12, 'queue_schema_unavailable' ],
		];
	}

	/** @dataProvider scopes */
	public function test_status_bootstrap_and_json( string $flag, string $yaml, ?int $blog_id, ?string $error ): void {
		if ( ! is_file( '/var/www/html/wp-config.php' ) || ! is_executable( '/usr/local/bin/wp' ) ) {
			self::markTestSkipped( 'Requires the wp-env CLI container.' );
		}

		// Check the actual registrations before init, then isolate this probe from
		// the installed site's queue and cron. No table creation or drop is needed.
		$bootstrap = <<<'CODE'
		WP_CLI::add_wp_hook( 'plugins_loaded', static function () {
			require_once WP_PLUGIN_DIR . '/pv-ms-offsite-backups/pv-ms-offsite-backups.php';
			$global = getenv( 'PV_TEST_GLOBAL' ) === 'yes';
			foreach ( [
				[ PV\MsOffsiteBackups\Schema::class, 'maybeCreateTables' ],
				[ PV\MsOffsiteBackups\Cron::class, 'maybeSchedule' ],
			] as $hook ) {
				$priority = has_action( 'init', $hook );
				if ( $global !== ( false !== $priority ) ) {
					WP_CLI::error( 'Incorrect init registration for ' . $hook[1] );
				}
				if ( false !== $priority ) {
					remove_action( 'init', $hook, $priority );
				}
			}
			add_filter( 'query', static function ( $sql ) {
				if ( ! str_contains( $sql, 'pv_ms_offsite_backup_queue' ) ) {
					return $sql;
				}
				if ( ! preg_match( '/^\s*(SHOW|SELECT)\b/i', $sql ) ) {
					WP_CLI::error( 'Unexpected queue write' );
				}
				return 'SELECT NULL WHERE 0';
			} );
		} );
		CODE;

		$config = tempnam( sys_get_temp_dir(), 'pv-cli-' );
		self::assertIsString( $config );
		try {
			file_put_contents( $config, '' === $yaml ? '' : "pv-ms-offsite-backups status:\n  site: {$yaml}\n" );
			$command = sprintf(
				'WP_CLI_CONFIG_PATH=%s PV_TEST_GLOBAL=%s /usr/local/bin/wp --path=/var/www/html --allow-root --skip-plugins --skip-themes --exec=%s pv-ms-offsite-backups status --format=json %s',
				escapeshellarg( $config ),
				null === $error ? 'yes' : 'no',
				escapeshellarg( $bootstrap ),
				'' === $flag ? '' : escapeshellarg( $flag )
			);
			exec( $command, $stdout, $exit );
		} finally {
			unlink( $config );
		}

		self::assertSame( null === $error ? 0 : 1, $exit );
		$json = json_decode( implode( "\n", $stdout ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $json );
		if ( null === $error ) {
			self::assertArrayHasKey( 'by_operation', $json );
			self::assertArrayNotHasKey( 'available', $json );
			return;
		}
		self::assertFalse( $json['available'] );
		self::assertSame( $blog_id, $json['blog_id'] );
		self::assertIsArray( $json['error'] );
		self::assertSame( $error, $json['error']['code'] );
	}
}

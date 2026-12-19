<?php
/**
 * Runtime wiring: classmap autoloader, then every WordPress hook registration.
 *
 * The plugin's public API is its hooks. Downstream modules and site code talk
 * to it with do_action() / apply_filters() under `pv/ms-offsite-backups/*`
 * rather than calling classes directly, keeping integrations loosely coupled
 * and every callback removable via remove_filter().
 */

declare(strict_types=1);

namespace PV\MsOffsiteBackups;

use WP_CLI;

use function add_action;
use function add_filter;
use function register_activation_hook;
use function register_deactivation_hook;
use function spl_autoload_register;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Classmap autoloader. No Composer autoloader at runtime, so the plugin
 * ships without vendor/ and cannot clash with another plugin's copy of a
 * dependency. Regenerate the map with `composer classmap`.
 */
spl_autoload_register(
	static function ( string $class ): void {
		static $map = null;

		if ( ! str_starts_with( $class, __NAMESPACE__ . '\\' ) ) {
			return;
		}

		$map ??= require __DIR__ . '/classmap.php';

		if ( is_array( $map ) && isset( $map[ $class ] ) && is_string( $map[ $class ] ) ) {
			require_once __DIR__ . $map[ $class ];
		}
	}
);

// Configuration defaults (site code overrides at default priority 10+).
add_filter( 'pv/ms-offsite-backups/config', [ Config::class, 'defaults' ], 0 );

// Network-wide schema and cron lifecycle.
register_activation_hook( PV_MS_OFFSITE_BACKUPS_FILE, [ Cron::class, 'activate' ] );
register_deactivation_hook( PV_MS_OFFSITE_BACKUPS_FILE, [ Cron::class, 'deactivate' ] );
add_filter( 'pv/ms-offsite-backups/create_tables', [ Schema::class, 'createTables' ] );

// A scoped CLI health check must report a missing schema without repairing it.
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! Cli\BackupCommand::isSiteStatusRequest() ) {
	add_action( 'init', [ Schema::class, 'maybeCreateTables' ], 0 );
	add_action( 'init', [ Cron::class, 'maybeSchedule' ], 10 );
}

// Public shared backup queue API.
add_filter( 'pv/ms-offsite-backups/queue_item', [ Queue\QueueApi::class, 'filterQueueItem' ], 10, 2 );
add_filter( 'pv/ms-offsite-backups/queue_many', [ Queue\QueueApi::class, 'filterQueueMany' ], 10, 2 );
add_filter( 'pv/ms-offsite-backups/queue_delete_prefix', [ Queue\QueueApi::class, 'filterQueueDeletePrefix' ], 10, 4 );
add_filter( 'pv/ms-offsite-backups/get_status', [ Queue\QueueApi::class, 'filterGetStatus' ], 10, 1 );
add_filter( 'pv/ms-offsite-backups/get_site_status', [ Queue\QueueApi::class, 'filterGetSiteStatus' ], 10, 2 );
add_filter( 'pv/ms-offsite-backups/resolve_s3_key', [ Queue\QueueApi::class, 'filterResolveS3Key' ], 10, 5 );
add_filter( 'default_site_option_main_site', [ Multisite::class, 'readMainSiteDefault' ], 10, 3 );
add_filter( 'pv/ms-offsite-backups/requeue_failed', [ Queue\QueueApi::class, 'filterRequeueFailed' ], 10, 2 );

// Single S3 sender (doubles as the recurring network WP-Cron hook).
add_filter( 'pv/ms-offsite-backups/process_queue', [ Sender\Sender::class, 'handleProcessQueue' ], 10, 2 );

// Built-in native WordPress media module (dogfoods the shared queue API).
add_action( 'init', [ Modules\NativeMedia::class, 'registerMeta' ], 10 );
add_action( 'add_attachment', [ Modules\NativeMedia::class, 'onAddAttachment' ], 10, 1 );
add_action( 'added_post_meta', [ Modules\NativeMedia::class, 'onAddedPostMeta' ], 10, 4 );
add_action( 'updated_post_meta', [ Modules\NativeMedia::class, 'onUpdatedPostMeta' ], 10, 4 );
add_action( 'delete_attachment', [ Modules\NativeMedia::class, 'onDeleteAttachment' ], 10, 1 );
add_action( 'pv/ms-offsite-backups/item_sent/native_media', [ Modules\NativeMedia::class, 'onItemSent' ], 10, 2 );
add_filter( 'pv/ms-offsite-backups/native_media/requeue_attachment', [ Modules\NativeMedia::class, 'filterRequeueAttachment' ], 10, 3 );

// Site deletion prefix pruning (fires after wp_blogs row removal; archives stay untouched).
add_action( 'wp_delete_site', [ Modules\SiteDeletion::class, 'onDeleteSite' ], 10, 1 );

// WP-CLI subcommands (lazy class registration).
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'pv-ms-offsite-backups', Cli\BackupCommand::class );
}

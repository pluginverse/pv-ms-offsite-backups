<?php
/**
 * Runs when the plugin is deleted from the Plugins screen. Drops the network
 * backup queue table, removes the schema version site option, and clears the
 * scheduled cron event on the main site.
 *
 * WordPress does not load the plugin here, so this file loads only Schema.
 * Keep this file parseable by PHP 7.4, like pv-ms-offsite-backups.php.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The class below needs PHP 8.4; on older PHP the plugin never ran.
if ( PHP_VERSION_ID < 80400 ) {
	return;
}

require_once __DIR__ . '/src/Schema.php';

PV\MsOffsiteBackups\Schema::uninstall();

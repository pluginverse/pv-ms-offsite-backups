<?php
/**
 * Plugin Name: PV Multisite Offsite Backups
 * Description: Network-wide offsite media backup queue and S3 sender for WordPress Multisite.
 * Version: 0.1.0
 * Requires at least: 6.9
 * Requires PHP: 8.4
 * Author: Plugin Verse
 * Author URI: https://github.com/pluginverse
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: pv-ms-offsite-backups
 * Network: true
 *
 * PV Multisite Offsite Backups
 * Copyright (C) 2026 Plugin Verse
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

// This file must stay parseable by old PHP so the guard below can run.
// Keep modern syntax (match, enums, readonly, ?->, named args) in src/.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( PHP_VERSION_ID < 80400 ) {
	$pv_ms_offsite_backups_php_notice = static function () {
		echo '<div class="notice notice-error"><p>'
			. esc_html__( 'PV Multisite Offsite Backups requires PHP 8.4 or higher.', 'pv-ms-offsite-backups' )
			. '</p></div>';
	};
	add_action( 'admin_notices', $pv_ms_offsite_backups_php_notice );
	add_action( 'network_admin_notices', $pv_ms_offsite_backups_php_notice );

	return;
}

if ( defined( 'PV_MS_OFFSITE_BACKUPS_FILE' ) ) {
	return;
}

define( 'PV_MS_OFFSITE_BACKUPS_FILE', __FILE__ );

require __DIR__ . '/src/hooks.php';

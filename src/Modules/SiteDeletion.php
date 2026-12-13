<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Modules;

use PV\MsOffsiteBackups\Config;
use PV\MsOffsiteBackups\Logger;
use PV\MsOffsiteBackups\Multisite;
use WP_Error;
use WP_Site;

/**
 * Queues a single `delete_prefix` item for `wp-content/uploads/sites/<blog_id>/`
 * once a subsite has been permanently removed from `$wpdb->blogs` (`wp_delete_site`).
 *
 * Hooked on `wp_delete_site` (not `wp_uninitialize_site`) so a concurrent queue
 * worker cannot claim the item before WordPress finishes deleting the site row,
 * and failed site deletions never enqueue a prefix delete. Archiving a site
 * does not fire `wp_delete_site`, so archived sites stay backed up in S3.
 */
final class SiteDeletion {

	public const string MODULE = 'site_cleanup';

	public static function onDeleteSite( WP_Site $old_site ): void {
		if ( ! Config::get()->siteDeletionEnabled ) {
			return;
		}

		$blog_id = (int) $old_site->blog_id;

		if ( $blog_id <= 0 || Multisite::isPrimaryRootSite( $blog_id ) ) {
			return;
		}

		$result = apply_filters(
			'pv/ms-offsite-backups/queue_delete_prefix',
			null,
			$blog_id,
			self::MODULE,
			'site:' . $blog_id
		);

		if ( $result instanceof WP_Error ) {
			Logger::logWpError( $result );
		}
	}
}

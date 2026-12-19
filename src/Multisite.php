<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups;

use Generator;
use WP_Site;

/**
 * Safe multisite helpers: guarded blog switching, fail-closed site-existence
 * checks, multi-network primary-site detection, and paginated network iteration.
 */
final class Multisite {

	/**
	 * Executes a callback in the context of the given site, always restoring the
	 * prior blog on exit. No-op on single-site installs or when already on the site.
	 *
	 * @template T
	 *
	 * @param callable(): T $callback
	 *
	 * @return T
	 */
	public static function withSite( int $blog_id, callable $callback ): mixed {
		if ( ! is_multisite() || get_current_blog_id() === $blog_id ) {
			return $callback();
		}

		switch_to_blog( $blog_id );

		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Executes a callback in the context of the network's main site.
	 *
	 * @template T
	 *
	 * @param callable(): T $callback
	 *
	 * @return T
	 */
	public static function withMainSite( callable $callback ): mixed {
		if ( ! is_multisite() ) {
			return $callback();
		}

		return self::withSite( self::primaryRootSiteId(), $callback );
	}

	/**
	 * Whether `$blog_id` is the single root site whose uploads live directly in
	 * `wp-content/uploads/` (not `wp-content/uploads/sites/<id>/`).
	 *
	 * On multi-network installs, secondary networks' main sites store uploads
	 * under `uploads/sites/<blog_id>/`, so only the main network's main site is
	 * treated as the root uploads site.
	 */
	public static function isPrimaryRootSite( int $blog_id ): bool {
		if ( $blog_id <= 0 ) {
			return false;
		}

		if ( ! is_multisite() ) {
			return true;
		}

		return self::primaryRootSiteId() === $blog_id;
	}

	/**
	 * Returns the blog ID of the main site on the main network.
	 */
	public static function primaryRootSiteId(): int {
		if ( ! is_multisite() ) {
			return get_current_blog_id();
		}

		return get_main_site_id( get_main_network_id() );
	}

	/**
	 * On a cold network, WP_Network otherwise persists its main_site discovery
	 * as a side effect of get_main_site_id(). Supply that same lookup in memory.
	 */
	public static function readMainSiteDefault( mixed $default, string $option = 'main_site', int $network_id = 0 ): mixed {
		unset( $option );
		if ( false !== $default || $network_id <= 0 || ! doing_filter( 'pv/ms-offsite-backups/resolve_s3_key' ) ) {
			return $default;
		}

		$network = get_network( $network_id );
		if ( null === $network ) {
			return 0;
		}

		$ids = get_sites( [
			'fields'     => 'ids',
			'number'     => 1,
			'domain'     => $network->domain,
			'path'       => $network->path,
			'network_id' => $network_id,
		] );

		return $ids[0] ?? 0;
	}

	/**
	 * Confirms whether a site currently exists in WordPress.
	 *
	 * Checks both WordPress's site lookup and `$wpdb->blogs` directly. Fails
	 * closed (returns `true`) if the database query errors so a transient DB
	 * failure can never authorize a destructive `delete_prefix`.
	 */
	public static function siteExists( int $blog_id ): bool {
		if ( $blog_id <= 0 ) {
			return false;
		}

		if ( ! is_multisite() ) {
			return get_current_blog_id() === $blog_id;
		}

		if ( get_site( $blog_id ) instanceof WP_Site ) {
			return true;
		}

		$wpdb       = Schema::db();
		$suppressed = $wpdb->suppress_errors();
		$row        = $wpdb->get_var(
			$wpdb->prepare( 'SELECT blog_id FROM %i WHERE blog_id = %d LIMIT 1', $wpdb->blogs, $blog_id )
		);
		$db_failed  = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );

		if ( $db_failed ) {
			Logger::error(
				'Database error while checking site existence; failing closed.',
				[ 'blog_id' => $blog_id, 'error' => $wpdb->last_error ]
			);

			return true;
		}

		return null !== $row;
	}

	/**
	 * Yields every site ID matching the query across the network using explicit
	 * pagination so large networks (>100 sites) are never truncated.
	 *
	 * Includes archived sites by default (archiving is not deleting) while
	 * excluding sites marked deleted unless the caller specifies otherwise.
	 *
	 * @param array<string, mixed> $query_args
	 *
	 * @return Generator<int, int>
	 */
	public static function iterateSiteIds( array $query_args = [], int $page_size = 100 ): Generator {
		if ( ! is_multisite() ) {
			yield get_current_blog_id();

			return;
		}

		$page_size = max( 1, $page_size );
		$offset    = 0;

		$base_args = [
			'deleted'                => 0,
			'orderby'                => 'id',
			'order'                  => 'ASC',
			'update_site_cache'      => false,
			'update_site_meta_cache' => false,
		];

		$filtered = apply_filters( 'pv/ms-offsite-backups/backfill_site_query_args', $query_args + $base_args );
		$raw      = is_array( $filtered ) ? $filtered : $query_args + $base_args;

		while ( true ) {
			$site_query = [
				'fields'                 => 'ids',
				'number'                 => $page_size,
				'offset'                 => $offset,
				'orderby'                => isset( $raw['orderby'] ) && is_string( $raw['orderby'] ) ? $raw['orderby'] : 'id',
				'order'                  => isset( $raw['order'] ) && is_string( $raw['order'] ) ? $raw['order'] : 'ASC',
				'update_site_cache'      => isset( $raw['update_site_cache'] ) && is_bool( $raw['update_site_cache'] ) && $raw['update_site_cache'],
				'update_site_meta_cache' => isset( $raw['update_site_meta_cache'] ) && is_bool( $raw['update_site_meta_cache'] ) && $raw['update_site_meta_cache'],
			];

			foreach ( [ 'deleted', 'archived', 'public', 'spam', 'mature', 'network_id' ] as $int_key ) {
				if ( isset( $raw[ $int_key ] ) && is_int( $raw[ $int_key ] ) ) {
					$site_query[ $int_key ] = $raw[ $int_key ];
				}
			}

			foreach ( [ 'site__in', 'site__not_in', 'network__in', 'network__not_in' ] as $list_key ) {
				if ( isset( $raw[ $list_key ] ) && is_array( $raw[ $list_key ] ) ) {
					$site_query[ $list_key ] = array_values( array_filter( $raw[ $list_key ], is_int( ... ) ) );
				}
			}

			/** @var list<int> $site_ids */
			$site_ids = get_sites( $site_query );

			if ( [] === $site_ids ) {
				break;
			}

			foreach ( $site_ids as $site_id ) {
				yield (int) $site_id;
			}

			if ( count( $site_ids ) < $page_size ) {
				break;
			}

			$offset += $page_size;
		}
	}
}

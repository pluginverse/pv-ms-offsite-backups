<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Queue;

use PV\MsOffsiteBackups\Config;
use PV\MsOffsiteBackups\Multisite;
use WP_Error;

/**
 * Validates relative upload paths, maps site paths to S3 keys mirroring the
 * WordPress/VIP uploads tree, and strictly validates site-deletion prefixes.
 */
final class PathResolver {

	public const int MAX_PATH_LENGTH = 1024;

	/**
	 * Normalizes and validates a file path relative to a site's uploads directory.
	 */
	public static function normalizeRelativePath( string $path ): string|WP_Error {
		$trimmed = ltrim( trim( $path ), '/ ' );

		$message = match ( true ) {
			'' === $trimmed                                   => 'Relative upload path must not be empty.',
			strlen( $trimmed ) > self::MAX_PATH_LENGTH        => 'Relative upload path exceeds maximum length.',
			str_contains( $path, "\0" )                       => 'Relative upload path must not contain null bytes.',
			str_contains( $trimmed, '\\' )                    => 'Relative upload path must use forward slashes.',
			1 === preg_match( '/[\x00-\x1F\x7F]/', $path )    => 'Relative upload path must not contain control characters.',
			1 === preg_match( '#^[a-z][a-z0-9+.-]*://#i', $trimmed ) => 'Expected an upload-relative path, not a URL.',
			self::hasDotSegment( $trimmed )                   => 'Relative upload path must not contain dot segments.',
			default                                           => null,
		};

		if ( null !== $message ) {
			return new WP_Error( 'invalid_relative_path', $message, [ 'path' => $path ] );
		}

		// Collapse redundant slashes inside the path.
		$collapsed = preg_replace( '#/+#', '/', $trimmed );

		return is_string( $collapsed ) ? $collapsed : $trimmed;
	}

	/**
	 * Builds the S3 object key for a site's upload file:
	 * - Subsites (including secondary-network main sites): `<prefix>wp-content/uploads/sites/<blog_id>/<relative_path>`
	 * - Primary root site / single site: `<prefix>wp-content/uploads/<relative_path>`
	 *
	 * Downstream code can customize keys via `pv/ms-offsite-backups/s3_key`.
	 */
	public static function buildObjectKey(
		int $blog_id,
		string $relative_path,
		string $module = '',
		string $object_ref = '',
	): string|WP_Error {
		if ( $blog_id <= 0 ) {
			return new WP_Error( 'invalid_blog_id', 'Site ID must be a positive integer.', [ 'blog_id' => $blog_id ] );
		}

		$normalized = self::normalizeRelativePath( $relative_path );

		if ( $normalized instanceof WP_Error ) {
			return $normalized;
		}

		$base = is_multisite() && ! Multisite::isPrimaryRootSite( $blog_id )
			? sprintf( 'wp-content/uploads/sites/%d/%s', $blog_id, $normalized )
			: sprintf( 'wp-content/uploads/%s', $normalized );

		$default_key = Config::get()->s3KeyPrefix . $base;
		$filtered    = apply_filters( 'pv/ms-offsite-backups/s3_key', $default_key, $blog_id, $normalized, $module, $object_ref );

		if ( ! is_string( $filtered ) ) {
			return new WP_Error( 'invalid_s3_key', 'The filtered S3 key must be a string.' );
		}

		return self::validateObjectKey( $filtered );
	}

	/**
	 * Builds the canonical S3 prefix for a subsite's uploads tree.
	 *
	 * Refuses the primary root site because its prefix (`wp-content/uploads/`)
	 * encloses every subsite under `wp-content/uploads/sites/`.
	 */
	public static function buildSitePrefix( int $blog_id ): string|WP_Error {
		if ( $blog_id <= 0 ) {
			return new WP_Error( 'invalid_blog_id', 'Site ID must be a positive integer.', [ 'blog_id' => $blog_id ] );
		}

		if ( ! is_multisite() || Multisite::isPrimaryRootSite( $blog_id ) ) {
			return new WP_Error(
				'main_site_prefix_forbidden',
				'Prefix deletion is only permitted for subsites, never the primary root site.',
				[ 'blog_id' => $blog_id ]
			);
		}

		return Config::get()->s3KeyPrefix . sprintf( 'wp-content/uploads/sites/%d/', $blog_id );
	}

	/**
	 * Strictly validates a `delete_prefix` target before queueing or sending.
	 *
	 * Only `<configured_prefix>wp-content/uploads/sites/<blog_id>/` is accepted,
	 * and the embedded site ID must match the item's `blog_id` and not be the
	 * primary root site.
	 */
	public static function validateDeletePrefix( string $prefix, int $blog_id ): ?WP_Error {
		$expected = self::buildSitePrefix( $blog_id );

		if ( $expected instanceof WP_Error ) {
			return $expected;
		}

		$matches = [];
		$pattern = '#^(?:[a-zA-Z0-9._-]+(?:/[a-zA-Z0-9._-]+)*/)?wp-content/uploads/sites/([1-9][0-9]*)/$#';

		if ( $prefix !== $expected || 1 !== preg_match( $pattern, $prefix, $matches ) || (int) $matches[1] !== $blog_id ) {
			return new WP_Error(
				'invalid_delete_prefix',
				'Delete prefix does not match the required wp-content/uploads/sites/<blog_id>/ shape.',
				[
					'prefix'   => $prefix,
					'expected' => $expected,
					'blog_id'  => $blog_id,
				]
			);
		}

		return null;
	}

	/**
	 * Resolves the absolute local (or stream-wrapper) file path for a queue item.
	 * Callers must already be in the item's blog context via Multisite::withSite().
	 */
	public static function resolveLocalFilePath( QueueItem $item ): string|WP_Error {
		$normalized = self::normalizeRelativePath( $item->relativePath );

		if ( $normalized instanceof WP_Error ) {
			return $normalized;
		}

		$upload_dir = wp_get_upload_dir();
		$basedir    = rtrim( $upload_dir['basedir'], '/\\' );
		$default    = '' !== $basedir ? $basedir . '/' . $normalized : '';

		$resolved = apply_filters( 'pv/ms-offsite-backups/resolve_file_path', $default, $item );

		if ( ! is_string( $resolved ) || '' === trim( $resolved ) || str_contains( $resolved, "\0" ) ) {
			return new WP_Error(
				'invalid_local_path',
				'Could not resolve a valid local file path for the queued item.',
				[ 'item_id' => $item->id, 'relative_path' => $item->relativePath ]
			);
		}

		return $resolved;
	}

	/**
	 * Validates a full S3 object key.
	 */
	public static function validateObjectKey( string $key ): string|WP_Error {
		$trimmed = ltrim( trim( $key ), '/' );

		$message = match ( true ) {
			'' === $trimmed                                   => 'S3 key must not be empty.',
			strlen( $trimmed ) > self::MAX_PATH_LENGTH        => 'S3 key exceeds maximum length.',
			str_contains( $key, "\0" )                        => 'S3 key must not contain null bytes.',
			str_contains( $trimmed, '\\' )                    => 'S3 key must not contain backslashes.',
			1 === preg_match( '/[\x00-\x1F\x7F]/', $key )     => 'S3 key must not contain control characters.',
			self::hasDotSegment( $trimmed )                   => 'S3 key must not contain dot segments.',
			str_ends_with( $trimmed, '/' )                    => 'S3 object key must not end with a trailing slash.',
			default                                           => null,
		};

		if ( null !== $message ) {
			return new WP_Error( 'invalid_s3_key', $message, [ 's3_key' => $key ] );
		}

		return $trimmed;
	}

	private static function hasDotSegment( string $path ): bool {
		return array_any( explode( '/', $path ), static fn ( string $segment ): bool => '.' === $segment || '..' === $segment );
	}
}

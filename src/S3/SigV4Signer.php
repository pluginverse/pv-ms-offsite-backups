<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\S3;

/**
 * Pure AWS Signature Version 4 request builder and signer for Amazon S3 and
 * S3-compatible endpoints.
 */
final class SigV4Signer {

	private const string ALGORITHM = 'AWS4-HMAC-SHA256';

	private const string SERVICE = 's3';

	/**
	 * Builds and signs an S3 HTTP request with AWS Signature Version 4.
	 *
	 * @param array<string, string> $query
	 * @param array<string, string> $headers
	 * @param ?string $payload_hash Precomputed SHA-256 of the immutable body for retries.
	 */
	public static function sign(
		S3Credentials $credentials,
		string $method,
		string $key = '',
		array $query = [],
		array $headers = [],
		string $body = '',
		?int $timestamp = null,
		?string $payload_hash = null,
	): S3Request {
		$method     = strtoupper( $method );
		$ts         = $timestamp ?? time();
		$amz_date   = gmdate( 'Ymd\THis\Z', $ts );
		$date_stamp = gmdate( 'Ymd', $ts );

		$endpoint      = self::resolveEndpoint( $credentials, $key );
		$canonical_uri = $endpoint['path'];
		$query_string  = self::canonicalQueryString( $query );
		if ( null === $payload_hash || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $payload_hash ) ) {
			$payload_hash = hash( 'sha256', $body );
		}

		// Normalize caller headers, stripping CR/LF to prevent header injection,
		// and attach mandatory SigV4 headers.
		$normalized = [];

		foreach ( $headers as $name => $value ) {
			$clean_name = strtolower( trim( str_replace( [ "\r", "\n", "\0" ], '', $name ) ) );
			if ( '' === $clean_name || 'authorization' === $clean_name ) {
				continue;
			}
			$normalized[ $clean_name ] = self::normalizeHeaderValue( $value );
		}

		$normalized['host']                 = $endpoint['host_header'];
		$normalized['x-amz-date']           = $amz_date;
		$normalized['x-amz-content-sha256'] = $payload_hash;

		if ( '' !== $credentials->sessionToken ) {
			$normalized['x-amz-security-token'] = self::normalizeHeaderValue( $credentials->sessionToken );
		}

		ksort( $normalized, SORT_STRING );

		$canonical_headers = '';

		foreach ( $normalized as $name => $value ) {
			$canonical_headers .= $name . ':' . $value . "\n";
		}

		$signed_headers = implode( ';', array_keys( $normalized ) );

		$canonical_request = implode(
			"\n",
			[
				$method,
				$canonical_uri,
				$query_string,
				$canonical_headers,
				$signed_headers,
				$payload_hash,
			]
		);

		$credential_scope = sprintf( '%s/%s/%s/aws4_request', $date_stamp, $credentials->region, self::SERVICE );
		$string_to_sign   = implode(
			"\n",
			[
				self::ALGORITHM,
				$amz_date,
				$credential_scope,
				hash( 'sha256', $canonical_request ),
			]
		);

		$signing_key = self::deriveSigningKey( $credentials->secretAccessKey, $date_stamp, $credentials->region );
		$signature   = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		$authorization = sprintf(
			'%s Credential=%s/%s, SignedHeaders=%s, Signature=%s',
			self::ALGORITHM,
			$credentials->accessKeyId,
			$credential_scope,
			$signed_headers,
			$signature
		);

		$request_headers                  = $normalized;
		$request_headers['authorization'] = $authorization;

		$url = sprintf(
			'%s://%s%s%s',
			$endpoint['scheme'],
			$endpoint['host_header'],
			$canonical_uri,
			'' !== $query_string ? '?' . $query_string : ''
		);

		return new S3Request(
			method: $method,
			url: $url,
			headers: $request_headers,
			body: $body,
			timeout: $credentials->requestTimeout,
		);
	}

	/**
	 * Resolves the target scheme, Host header, and RFC 3986 encoded URI path for
	 * virtual-hosted-style, path-style, dotted-bucket, and custom-endpoint S3 URLs.
	 *
	 * Preserves any leading slashes belonging to `$key` so `/a` and `a` remain
	 * distinct object keys.
	 *
	 * @return array{scheme: string, host_header: string, path: string}
	 */
	public static function resolveEndpoint( S3Credentials $credentials, string $key ): array {
		$encoded_key = '' !== $key ? self::encodePathSegments( $key ) : '';

		if ( '' !== $credentials->endpoint ) {
			$parsed = wp_parse_url( $credentials->endpoint );
			$scheme = is_array( $parsed ) && isset( $parsed['scheme'] )
				? strtolower( $parsed['scheme'] )
				: 'https';
			$host   = is_array( $parsed ) && isset( $parsed['host'] )
				? $parsed['host']
				: '';
			$port   = is_array( $parsed ) && isset( $parsed['port'] )
				? $parsed['port']
				: null;
			$base   = is_array( $parsed ) && isset( $parsed['path'] )
				? trim( $parsed['path'], '/' )
				: '';

			$use_path_style = $credentials->usePathStyle
				|| self::isIpOrLocalhost( $host )
				|| ( 'https' === $scheme && str_contains( $credentials->bucket, '.' ) );

			$target_host = $use_path_style ? $host : $credentials->bucket . '.' . $host;
			$host_header = self::formatHostHeader( $target_host, $scheme, $port );

			$prefix_segments = [];

			if ( '' !== $base ) {
				$prefix_segments[] = self::encodePathSegments( $base );
			}

			if ( $use_path_style ) {
				$prefix_segments[] = rawurlencode( $credentials->bucket );
			}

			$prefix_path = [] !== $prefix_segments ? '/' . implode( '/', $prefix_segments ) : '';

			if ( '' !== $encoded_key ) {
				$path = $prefix_path . '/' . $encoded_key;
			} else {
				$path = '' !== $prefix_path ? $prefix_path : '/';
			}

			return [
				'scheme'      => $scheme,
				'host_header' => $host_header,
				'path'        => $path,
			];
		}

		// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- AWS S3 backup API endpoint hostname, not frontend asset offloading.
		$domain_suffix = str_starts_with( $credentials->region, 'cn-' ) ? 'amazonaws.com.cn' : 'amazonaws.com';

		// Fall back to path-style when the bucket name contains dots, because
		// *.s3.<region>.amazonaws.com wildcard certs cover only one DNS label.
		$use_path_style = $credentials->usePathStyle || str_contains( $credentials->bucket, '.' );

		if ( $use_path_style ) {
			$host = sprintf( 's3.%s.%s', $credentials->region, $domain_suffix );
			$path = '/' . rawurlencode( $credentials->bucket ) . ( '' !== $encoded_key ? '/' . $encoded_key : '' );
		} else {
			$host = sprintf( '%s.s3.%s.%s', $credentials->bucket, $credentials->region, $domain_suffix );
			$path = '/' . $encoded_key;
		}

		return [
			'scheme'      => 'https',
			'host_header' => $host,
			'path'        => $path,
		];
	}

	/**
	 * Builds the SigV4 canonical query string: keys and values RFC 3986 encoded,
	 * sorted lexicographically by encoded name then encoded value (`strcmp`),
	 * with `=` always present.
	 *
	 * @param array<string, string> $query
	 */
	public static function canonicalQueryString( array $query ): string {
		if ( [] === $query ) {
			return '';
		}

		$pairs = [];

		foreach ( $query as $name => $value ) {
			$pairs[] = [ rawurlencode( (string) $name ), rawurlencode( $value ) ];
		}

		usort(
			$pairs,
			static fn ( array $a, array $b ): int => strcmp( $a[0], $b[0] ) ?: strcmp( $a[1], $b[1] )
		);

		return implode(
			'&',
			array_map(
				static fn ( array $pair ): string => $pair[0] . '=' . $pair[1],
				$pairs
			)
		);
	}

	/**
	 * Encodes each `/`-delimited segment with RFC 3986 percent-encoding while
	 * preserving `/` path separators.
	 */
	public static function encodePathSegments( string $path ): string {
		$segments = explode( '/', $path );

		return implode( '/', array_map( rawurlencode( ... ), $segments ) );
	}

	private static function deriveSigningKey( string $secret_access_key, string $date_stamp, string $region ): string {
		$k_date    = hash_hmac( 'sha256', $date_stamp, 'AWS4' . $secret_access_key, true );
		$k_region  = hash_hmac( 'sha256', $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', self::SERVICE, $k_region, true );

		return hash_hmac( 'sha256', 'aws4_request', $k_service, true );
	}

	private static function normalizeHeaderValue( string $value ): string {
		$clean     = str_replace( [ "\r", "\n", "\0" ], ' ', $value );
		$collapsed = preg_replace( '/[ \t]+/', ' ', trim( $clean ) );

		return is_string( $collapsed ) ? $collapsed : trim( $clean );
	}

	private static function formatHostHeader( string $host, string $scheme, ?int $port ): string {
		if ( null === $port ) {
			return $host;
		}

		$is_default_port = ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port );

		return $is_default_port ? $host : $host . ':' . $port;
	}

	private static function isIpOrLocalhost( string $host ): bool {
		$bare = trim( strtolower( $host ), '[]' );

		return 'localhost' === $bare
			|| str_ends_with( $bare, '.localhost' )
			|| false !== filter_var( $bare, FILTER_VALIDATE_IP );
	}
}

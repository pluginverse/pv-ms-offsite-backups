<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\S3;

use LogicException;
use PV\MsOffsiteBackups\Config;
use SensitiveParameter;
use WP_Error;

/**
 * Immutable S3 connection and signing configuration.
 *
 * Credentials are never stored in WordPress options. Site code supplies them
 * through the `pv/ms-offsite-backups/s3_credentials` filter (or inside the `s3`
 * key of `pv/ms-offsite-backups/config`), reading from environment variables,
 * constants, or a secrets vault.
 */
final readonly class S3Credentials {

	private const array ALLOWED_SSE_VALUES = [ '', 'AES256', 'aws:kms', 'aws:kms:dsse' ];

	public function __construct(
		public string $bucket,
		public string $region,
		public string $accessKeyId,
		#[SensitiveParameter]
		public string $secretAccessKey,
		#[SensitiveParameter]
		public string $sessionToken = '',
		public string $endpoint = '',
		public bool $usePathStyle = false,
		public string $storageClass = Config::DEFAULT_S3_STORAGE_CLASS,
		public string $serverSideEncryption = Config::DEFAULT_S3_SERVER_SIDE_ENCRYPTION,
		public int $requestTimeout = Config::DEFAULT_S3_REQUEST_TIMEOUT,
		public int $multipartThreshold = Config::MIN_MULTIPART_BYTES,
		public int $multipartChunkSize = Config::MIN_MULTIPART_BYTES,
		public int $httpMaxRetries = Config::DEFAULT_S3_HTTP_MAX_RETRIES,
	) {
	}

	/**
	 * Builds validated credentials by combining `Config::get()->s3` with the
	 * `pv/ms-offsite-backups/s3_credentials` filter.
	 */
	public static function fromConfig(): self|WP_Error {
		$base     = Config::get()->s3;
		$filtered = apply_filters( 'pv/ms-offsite-backups/s3_credentials', $base );
		$raw      = is_array( $filtered ) ? $filtered + $base : $base;

		$bucket        = isset( $raw['bucket'] ) && is_string( $raw['bucket'] ) ? trim( $raw['bucket'] ) : '';
		$region        = isset( $raw['region'] ) && is_string( $raw['region'] ) ? trim( $raw['region'] ) : Config::DEFAULT_S3_REGION;
		$access_key    = isset( $raw['access_key_id'] ) && is_string( $raw['access_key_id'] ) ? trim( $raw['access_key_id'] ) : '';
		$secret_key    = isset( $raw['secret_access_key'] ) && is_string( $raw['secret_access_key'] ) ? trim( $raw['secret_access_key'] ) : '';
		$session_token = isset( $raw['session_token'] ) && is_string( $raw['session_token'] ) ? trim( $raw['session_token'] ) : '';
		$endpoint      = isset( $raw['endpoint'] ) && is_string( $raw['endpoint'] ) ? trim( $raw['endpoint'] ) : '';
		$storage_class = isset( $raw['storage_class'] ) && is_string( $raw['storage_class'] )
			? trim( $raw['storage_class'] )
			: Config::DEFAULT_S3_STORAGE_CLASS;
		$sse           = isset( $raw['server_side_encryption'] ) && is_string( $raw['server_side_encryption'] )
			? trim( $raw['server_side_encryption'] )
			: Config::DEFAULT_S3_SERVER_SIDE_ENCRYPTION;

		$error_message = match ( true ) {
			'' === $bucket                                                                 => 'S3 bucket is not configured.',
			1 !== preg_match( '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket )            => 'S3 bucket name is invalid.',
			'' === $region || 1 !== preg_match( '/^[a-z0-9-]+$/', $region )                => 'S3 region is invalid.',
			'' === $access_key                                                             => 'S3 access_key_id is not configured.',
			'' === $secret_key                                                             => 'S3 secret_access_key is not configured.',
			'' !== $endpoint && ! self::isValidEndpoint( $endpoint )                       => 'S3 endpoint must be a valid http or https URL.',
			'' !== $storage_class && 1 !== preg_match( '/^[A-Z0-9_]{1,64}$/', $storage_class ) => 'S3 storage_class is invalid.',
			! in_array( $sse, self::ALLOWED_SSE_VALUES, true )                             => 'S3 server_side_encryption must be empty, AES256, aws:kms, or aws:kms:dsse.',
			default                                                                        => null,
		};

		if ( null !== $error_message ) {
			return new WP_Error( 's3_misconfigured', $error_message );
		}

		$use_path_style  = isset( $raw['use_path_style'] ) && is_bool( $raw['use_path_style'] ) && $raw['use_path_style'];
		$request_timeout = isset( $raw['request_timeout'] ) && is_int( $raw['request_timeout'] ) && $raw['request_timeout'] > 0
			? $raw['request_timeout']
			: Config::DEFAULT_S3_REQUEST_TIMEOUT;
		$threshold       = isset( $raw['multipart_threshold'] ) && is_int( $raw['multipart_threshold'] ) && $raw['multipart_threshold'] >= Config::MIN_MULTIPART_BYTES
			? $raw['multipart_threshold']
			: Config::MIN_MULTIPART_BYTES;
		$chunk_size      = isset( $raw['multipart_chunk_size'] ) && is_int( $raw['multipart_chunk_size'] ) && $raw['multipart_chunk_size'] >= Config::MIN_MULTIPART_BYTES
			? $raw['multipart_chunk_size']
			: Config::MIN_MULTIPART_BYTES;
		$http_retries    = isset( $raw['http_max_retries'] ) && is_int( $raw['http_max_retries'] ) && $raw['http_max_retries'] >= 0
			? $raw['http_max_retries']
			: Config::DEFAULT_S3_HTTP_MAX_RETRIES;

		return new self(
			bucket: $bucket,
			region: $region,
			accessKeyId: $access_key,
			secretAccessKey: $secret_key,
			sessionToken: $session_token,
			endpoint: rtrim( $endpoint, '/' ),
			usePathStyle: $use_path_style,
			storageClass: $storage_class,
			serverSideEncryption: $sse,
			requestTimeout: $request_timeout,
			multipartThreshold: $threshold,
			multipartChunkSize: $chunk_size,
			httpMaxRetries: $http_retries,
		);
	}

	/**
	 * Prevents accidentally persisting S3 credentials via PHP serialization.
	 *
	 * @return never
	 */
	public function __serialize(): array {
		throw new LogicException( 'S3Credentials must not be serialized.' );
	}

	/**
	 * Redacts secrets if dumped or logged.
	 *
	 * @return array<string, mixed>
	 */
	public function __debugInfo(): array {
		return [
			'bucket'               => $this->bucket,
			'region'               => $this->region,
			'accessKeyId'          => $this->accessKeyId,
			'secretAccessKey'      => '[REDACTED]',
			'sessionToken'         => '' !== $this->sessionToken ? '[REDACTED]' : '',
			'endpoint'             => $this->endpoint,
			'usePathStyle'         => $this->usePathStyle,
			'storageClass'         => $this->storageClass,
			'serverSideEncryption' => $this->serverSideEncryption,
			'requestTimeout'       => $this->requestTimeout,
			'multipartThreshold'   => $this->multipartThreshold,
			'multipartChunkSize'   => $this->multipartChunkSize,
			'httpMaxRetries'       => $this->httpMaxRetries,
		];
	}

	private static function isValidEndpoint( string $endpoint ): bool {
		$parsed = wp_parse_url( $endpoint );

		if ( ! is_array( $parsed ) ) {
			return false;
		}

		$scheme = isset( $parsed['scheme'] ) ? strtolower( $parsed['scheme'] ) : '';
		$host   = $parsed['host'] ?? '';

		return in_array( $scheme, [ 'http', 'https' ], true ) && '' !== $host;
	}
}

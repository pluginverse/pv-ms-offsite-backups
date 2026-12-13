<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups;

use LogicException;

/**
 * Immutable network configuration built from the `pv/ms-offsite-backups/config`
 * filter. Defaults enter at priority 0 so site code at the default priority (10)
 * overrides them without needing a database settings screen.
 *
 * @phpstan-type S3ConfigArray array{
 *     bucket: string,
 *     region: string,
 *     access_key_id: string,
 *     secret_access_key: string,
 *     session_token: string,
 *     endpoint: string,
 *     use_path_style: bool,
 *     storage_class: string,
 *     server_side_encryption: string,
 *     request_timeout: int,
 *     multipart_threshold: int,
 *     multipart_chunk_size: int,
 *     http_max_retries: int,
 * }
 */
final class Config {

	public const int DEFAULT_BATCH_SIZE = 100;

	public const float DEFAULT_TIME_BUDGET_SECONDS = 45.0;

	public const int DEFAULT_MAX_ATTEMPTS = 5;

	public const int DEFAULT_DELETE_CAP_PER_RUN = 500;

	public const int DEFAULT_LEASE_SECONDS = 300;

	public const int DEFAULT_CIRCUIT_BREAKER_THRESHOLD = 5;

	public const string DEFAULT_CRON_SCHEDULE = 'hourly';

	public const string DEFAULT_NATIVE_MEDIA_META_KEY = 'backup_sent_at';

	public const string DEFAULT_S3_REGION = 'us-east-1';

	public const string DEFAULT_S3_STORAGE_CLASS = 'GLACIER_IR';

	public const string DEFAULT_S3_SERVER_SIDE_ENCRYPTION = 'AES256';

	public const int DEFAULT_S3_REQUEST_TIMEOUT = 120;

	/** 5 MiB minimum multipart threshold and part size required by S3. */
	public const int MIN_MULTIPART_BYTES = 5_242_880;

	public const int DEFAULT_S3_HTTP_MAX_RETRIES = 2;

	private static ?self $instance = null;

	/**
	 * Default values registered on `pv/ms-offsite-backups/config` at priority 0.
	 *
	 * @param array<string, mixed> $config
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults( array $config ): array {
		return $config + [
			'log_level'                 => LogLevel::Error->value,
			'batch_size'                => self::DEFAULT_BATCH_SIZE,
			'time_budget_seconds'       => self::DEFAULT_TIME_BUDGET_SECONDS,
			'max_attempts'              => self::DEFAULT_MAX_ATTEMPTS,
			'delete_cap_per_run'        => self::DEFAULT_DELETE_CAP_PER_RUN,
			'lease_seconds'             => self::DEFAULT_LEASE_SECONDS,
			'circuit_breaker_threshold' => self::DEFAULT_CIRCUIT_BREAKER_THRESHOLD,
			'cron_enabled'              => true,
			'cron_schedule'             => self::DEFAULT_CRON_SCHEDULE,
			'native_media_enabled'      => true,
			'native_media_meta_key'     => self::DEFAULT_NATIVE_MEDIA_META_KEY,
			'site_deletion_enabled'     => true,
			's3_key_prefix'             => '',
			's3'                        => [],
		];
	}

	/**
	 * Built once per process. Call reset() in tests when filters change.
	 */
	public static function get(): self {
		if ( self::$instance instanceof self ) {
			return self::$instance;
		}

		$warnings       = [];
		$filtered       = apply_filters( 'pv/ms-offsite-backups/config', [] );
		$instance       = self::build( is_array( $filtered ) ? $filtered : [], $warnings );
		self::$instance = $instance;

		// Logged only after the instance is stored: Logger reads Config::get().
		self::logWarnings( $warnings );

		return $instance;
	}

	public static function reset(): void {
		self::$instance = null;
	}

	/**
	 * @param array<mixed> $config
	 */
	public static function fromArray( array $config ): self {
		$warnings = [];
		$built    = self::build( $config, $warnings );
		self::logWarnings( $warnings );

		return $built;
	}

	/**
	 * @param S3ConfigArray $s3
	 */
	public function __construct(
		public readonly LogLevel $logLevel,
		public readonly int $batchSize = self::DEFAULT_BATCH_SIZE,
		public readonly float $timeBudgetSeconds = self::DEFAULT_TIME_BUDGET_SECONDS,
		public readonly int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
		public readonly int $deleteCapPerRun = self::DEFAULT_DELETE_CAP_PER_RUN,
		public readonly int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
		public readonly int $circuitBreakerThreshold = self::DEFAULT_CIRCUIT_BREAKER_THRESHOLD,
		public readonly bool $cronEnabled = true,
		public readonly string $cronSchedule = self::DEFAULT_CRON_SCHEDULE,
		public readonly bool $nativeMediaEnabled = true,
		public readonly string $nativeMediaMetaKey = self::DEFAULT_NATIVE_MEDIA_META_KEY,
		public readonly bool $siteDeletionEnabled = true,
		public readonly string $s3KeyPrefix = '',
		public readonly array $s3 = [
			'bucket'                 => '',
			'region'                 => self::DEFAULT_S3_REGION,
			'access_key_id'          => '',
			'secret_access_key'      => '',
			'session_token'          => '',
			'endpoint'               => '',
			'use_path_style'         => false,
			'storage_class'          => self::DEFAULT_S3_STORAGE_CLASS,
			'server_side_encryption' => self::DEFAULT_S3_SERVER_SIDE_ENCRYPTION,
			'request_timeout'        => self::DEFAULT_S3_REQUEST_TIMEOUT,
			'multipart_threshold'    => self::MIN_MULTIPART_BYTES,
			'multipart_chunk_size'   => self::MIN_MULTIPART_BYTES,
			'http_max_retries'       => self::DEFAULT_S3_HTTP_MAX_RETRIES,
		],
	) {
	}

	/**
	 * Prevents accidentally persisting configuration containing S3 credentials.
	 *
	 * @return never
	 */
	public function __serialize(): array {
		throw new LogicException( 'Config must not be serialized.' );
	}

	/**
	 * Redacts credentials if a Config instance is inspected in logs or dumps.
	 *
	 * @return array<string, mixed>
	 */
	public function __debugInfo(): array {
		$s3                      = $this->s3;
		$s3['secret_access_key'] = '' !== $s3['secret_access_key'] ? '[REDACTED]' : '';
		$s3['session_token']     = '' !== $s3['session_token'] ? '[REDACTED]' : '';

		return [
			'logLevel'                => $this->logLevel,
			'batchSize'               => $this->batchSize,
			'timeBudgetSeconds'       => $this->timeBudgetSeconds,
			'maxAttempts'             => $this->maxAttempts,
			'deleteCapPerRun'         => $this->deleteCapPerRun,
			'leaseSeconds'            => $this->leaseSeconds,
			'circuitBreakerThreshold' => $this->circuitBreakerThreshold,
			'cronEnabled'             => $this->cronEnabled,
			'cronSchedule'            => $this->cronSchedule,
			'nativeMediaEnabled'      => $this->nativeMediaEnabled,
			'nativeMediaMetaKey'      => $this->nativeMediaMetaKey,
			'siteDeletionEnabled'     => $this->siteDeletionEnabled,
			's3KeyPrefix'             => $this->s3KeyPrefix,
			's3'                      => $s3,
		];
	}

	/**
	 * @param array<mixed>                              $config
	 * @param list<array{string, array<string, mixed>}> $warnings
	 */
	private static function build( array $config, array &$warnings ): self {
		$level = self::logLevel( $config['log_level'] ?? null, $warnings );

		return new self(
			logLevel: $level,
			batchSize: self::nonNegativeInt( $config['batch_size'] ?? null, self::DEFAULT_BATCH_SIZE, 'batch_size', $warnings ),
			timeBudgetSeconds: self::nonNegativeFloat( $config['time_budget_seconds'] ?? null, self::DEFAULT_TIME_BUDGET_SECONDS, 'time_budget_seconds', $warnings ),
			maxAttempts: self::positiveInt( $config['max_attempts'] ?? null, self::DEFAULT_MAX_ATTEMPTS, 'max_attempts', $warnings ),
			deleteCapPerRun: self::nonNegativeInt( $config['delete_cap_per_run'] ?? null, self::DEFAULT_DELETE_CAP_PER_RUN, 'delete_cap_per_run', $warnings ),
			leaseSeconds: self::positiveInt( $config['lease_seconds'] ?? null, self::DEFAULT_LEASE_SECONDS, 'lease_seconds', $warnings ),
			circuitBreakerThreshold: self::nonNegativeInt( $config['circuit_breaker_threshold'] ?? null, self::DEFAULT_CIRCUIT_BREAKER_THRESHOLD, 'circuit_breaker_threshold', $warnings ),
			cronEnabled: self::boolValue( $config['cron_enabled'] ?? null, true, 'cron_enabled', $warnings ),
			cronSchedule: self::nonEmptyString( $config['cron_schedule'] ?? null, self::DEFAULT_CRON_SCHEDULE, 'cron_schedule', $warnings ),
			nativeMediaEnabled: self::boolValue( $config['native_media_enabled'] ?? null, true, 'native_media_enabled', $warnings ),
			nativeMediaMetaKey: self::metaKey( $config['native_media_meta_key'] ?? null, $warnings ),
			siteDeletionEnabled: self::boolValue( $config['site_deletion_enabled'] ?? null, true, 'site_deletion_enabled', $warnings ),
			s3KeyPrefix: self::keyPrefix( $config['s3_key_prefix'] ?? null, $warnings ),
			s3: self::s3Config( $config['s3'] ?? null, $warnings ),
		);
	}

	/**
	 * @param list<array{string, array<string, mixed>}> $warnings
	 */
	private static function logLevel( mixed $value, array &$warnings ): LogLevel {
		if ( null === $value ) {
			return LogLevel::Error;
		}

		$resolved = is_int( $value ) ? LogLevel::tryFrom( $value ) : null;

		if ( $resolved instanceof LogLevel ) {
			return $resolved;
		}

		$warnings[] = [ 'The log_level setting is invalid; using error.', [ 'log_level' => $value ] ];

		return LogLevel::Error;
	}

	/**
	 * @param list<array{string, array<string, mixed>}> $warnings
	 */
	private static function positiveInt( mixed $value, int $default, string $name, array &$warnings ): int {
		if ( null === $value ) {
			return $default;
		}

		if ( is_int( $value ) && $value > 0 ) {
			return $value;
		}

		$warnings[] = [ "The {$name} setting must be a positive integer; using default.", [ $name => $value ] ];

		return $default;
	}

	/**
	 * @param list<array{string, array<string, mixed>}> $warnings
	 */
	private static function nonNegativeInt( mixed $value, int $default, string $name, array &$warnings ): int {
		if ( null === $value ) {
			return $default;
		}

		if ( is_int( $value ) && $value >= 0 ) {
			return $value;
		}

		$warnings[] = [ "The {$name} setting must be a non-negative integer; using default.", [ $name => $value ] ];

		return $default;
	}

	/**
	 * @param list<array{string, array<string, mixed>}> $warnings
	 */
	private static function nonNegativeFloat( mixed $value, float $default, string $name, array &$warnings ): float {
		if ( null === $value ) {
			return $default;
		}

		if ( ( is_int( $value ) || is_float( $value ) ) && (float) $value >= 0.0 ) {
			return (float) $value;
		}

		$warnings[] = [ "The {$name} setting must be a non-negative number; using default.", [ $name => $value ] ];

		return $default;
	}

	/**
	 * @param list<array{string, array<string, mixed>}> $warnings
	 */
	private static function boolValue( mixed $value, bool $default, string $name, array &$warnings ): bool {
		if ( null === $value ) {
			return $default;
		}

		if ( is_bool( $value ) ) {
			return $value;
		}

		$warnings[] = [ "The {$name} setting must be a boolean; using default.", [ $name => $value ] ];

		return $default;
	}

	/**
	 * @param list<array{string, array<string, mixed>}> $warnings
	 */
	private static function nonEmptyString( mixed $value, string $default, string $name, array &$warnings ): string {
		if ( null === $value ) {
			return $default;
		}

		if ( is_string( $value ) && '' !== trim( $value ) ) {
			return trim( $value );
		}

		$warnings[] = [ "The {$name} setting must be a non-empty string; using default.", [ $name => $value ] ];

		return $default;
	}

	/**
	 * @param list<array{string, array<string, mixed>}> $warnings
	 */
	private static function metaKey( mixed $value, array &$warnings ): string {
		if ( null === $value ) {
			return self::DEFAULT_NATIVE_MEDIA_META_KEY;
		}

		if ( is_string( $value ) && 1 === preg_match( '/^[a-zA-Z0-9_-]{1,128}$/', $value ) ) {
			return $value;
		}

		$warnings[] = [ 'The native_media_meta_key setting is invalid; using default.', [ 'native_media_meta_key' => $value ] ];

		return self::DEFAULT_NATIVE_MEDIA_META_KEY;
	}

	/**
	 * Normalizes and validates the optional bucket key prefix. Allowed characters
	 * strictly match the `delete_prefix` validation pattern so configured prefixes
	 * never fail prefix-delete validation.
	 *
	 * @param list<array{string, array<string, mixed>}> $warnings
	 */
	private static function keyPrefix( mixed $value, array &$warnings ): string {
		if ( null === $value || '' === $value ) {
			return '';
		}

		if ( ! is_string( $value ) ) {
			$warnings[] = [ 'The s3_key_prefix setting must be a string; using empty prefix.', [ 's3_key_prefix' => $value ] ];

			return '';
		}

		$trimmed = trim( $value, " \t\n\r\0\x0B/" );

		if ( '' === $trimmed ) {
			return '';
		}

		if (
			str_contains( $trimmed, '..' )
			|| str_contains( $trimmed, '//' )
			|| 1 !== preg_match( '#^[a-zA-Z0-9._-]+(?:/[a-zA-Z0-9._-]+)*$#', $trimmed )
		) {
			$warnings[] = [ 'The s3_key_prefix setting contains invalid path characters; using empty prefix.', [ 's3_key_prefix' => $value ] ];

			return '';
		}

		return $trimmed . '/';
	}

	/**
	 * @param list<array{string, array<string, mixed>}> $warnings
	 *
	 * @return S3ConfigArray
	 */
	private static function s3Config( mixed $value, array &$warnings ): array {
		if ( null !== $value && ! is_array( $value ) ) {
			$warnings[] = [ 'The s3 setting must be an array; ignoring value.', [] ];
			$value      = [];
		}

		$raw = is_array( $value ) ? $value : [];

		$multipart_threshold = self::positiveInt(
			$raw['multipart_threshold'] ?? null,
			self::MIN_MULTIPART_BYTES,
			's3.multipart_threshold',
			$warnings
		);
		$multipart_chunk = self::positiveInt(
			$raw['multipart_chunk_size'] ?? null,
			self::MIN_MULTIPART_BYTES,
			's3.multipart_chunk_size',
			$warnings
		);

		return [
			'bucket'                 => isset( $raw['bucket'] ) && is_string( $raw['bucket'] ) ? trim( $raw['bucket'] ) : '',
			'region'                 => self::nonEmptyString( $raw['region'] ?? null, self::DEFAULT_S3_REGION, 's3.region', $warnings ),
			'access_key_id'          => isset( $raw['access_key_id'] ) && is_string( $raw['access_key_id'] ) ? trim( $raw['access_key_id'] ) : '',
			'secret_access_key'      => isset( $raw['secret_access_key'] ) && is_string( $raw['secret_access_key'] ) ? trim( $raw['secret_access_key'] ) : '',
			'session_token'          => isset( $raw['session_token'] ) && is_string( $raw['session_token'] ) ? trim( $raw['session_token'] ) : '',
			'endpoint'               => isset( $raw['endpoint'] ) && is_string( $raw['endpoint'] ) ? trim( $raw['endpoint'] ) : '',
			'use_path_style'         => self::boolValue( $raw['use_path_style'] ?? null, false, 's3.use_path_style', $warnings ),
			'storage_class'          => isset( $raw['storage_class'] ) && is_string( $raw['storage_class'] ) ? trim( $raw['storage_class'] ) : self::DEFAULT_S3_STORAGE_CLASS,
			'server_side_encryption' => isset( $raw['server_side_encryption'] ) && is_string( $raw['server_side_encryption'] ) ? trim( $raw['server_side_encryption'] ) : self::DEFAULT_S3_SERVER_SIDE_ENCRYPTION,
			'request_timeout'        => self::positiveInt( $raw['request_timeout'] ?? null, self::DEFAULT_S3_REQUEST_TIMEOUT, 's3.request_timeout', $warnings ),
			'multipart_threshold'    => max( self::MIN_MULTIPART_BYTES, $multipart_threshold ),
			'multipart_chunk_size'   => max( self::MIN_MULTIPART_BYTES, $multipart_chunk ),
			'http_max_retries'       => self::nonNegativeInt( $raw['http_max_retries'] ?? null, self::DEFAULT_S3_HTTP_MAX_RETRIES, 's3.http_max_retries', $warnings ),
		];
	}

	/**
	 * @param list<array{string, array<string, mixed>}> $warnings
	 */
	private static function logWarnings( array $warnings ): void {
		foreach ( $warnings as [ $message, $context ] ) {
			Logger::warning( $message, $context );
		}
	}
}

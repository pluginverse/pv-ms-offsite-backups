<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\S3;

/**
 * Signed S3 HTTP request ready for transport.
 */
final readonly class S3Request {

	private const array REDACTED_HEADER_NAMES = [
		'authorization',
		'x-amz-security-token',
		'x-amz-server-side-encryption-customer-key',
		'x-amz-copy-source-server-side-encryption-customer-key',
	];

	/**
	 * @param array<string, string> $headers
	 */
	public function __construct(
		public string $method,
		public string $url,
		public array $headers,
		public string $body = '',
		public int $timeout = 120,
	) {
	}

	/**
	 * Copy of headers with authentication and customer encryption keys redacted
	 * for safe diagnostic logging.
	 *
	 * @return array<string, string>
	 */
	public function redactedHeaders(): array {
		$redacted = [];

		foreach ( $this->headers as $name => $value ) {
			$lower             = strtolower( $name );
			$redacted[ $name ] = in_array( $lower, self::REDACTED_HEADER_NAMES, true )
				? '[REDACTED]'
				: $value;
		}

		return $redacted;
	}
}

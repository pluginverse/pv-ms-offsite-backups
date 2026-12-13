<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\S3;

use SimpleXMLElement;

/**
 * Normalized HTTP response from S3 with memoized safe XML parsing.
 */
final class S3Response {

	private ?SimpleXMLElement $parsedXml = null;

	private bool $xmlAttempted = false;

	/**
	 * @param array<string, string> $headers Lowercased response header map.
	 */
	public function __construct(
		public readonly int $statusCode,
		public readonly array $headers,
		public readonly string $body,
	) {
	}

	public function isSuccess(): bool {
		return $this->statusCode >= 200 && $this->statusCode < 300;
	}

	public function header( string $name ): string {
		return $this->headers[ strtolower( $name ) ] ?? '';
	}

	public function etag(): string {
		return trim( $this->header( 'etag' ), '"' );
	}

	/**
	 * Extracts the `<Code>` from an S3 XML `<Error>` response body, if present.
	 */
	public function s3ErrorCode(): string {
		$xml = $this->parseXml();

		if ( ! $xml instanceof SimpleXMLElement || 'Error' !== $xml->getName() ) {
			return '';
		}

		return trim( (string) $xml->Code );
	}

	/**
	 * Extracts the `<Message>` from an S3 XML `<Error>` response body, if present.
	 */
	public function s3ErrorMessage(): string {
		$xml = $this->parseXml();

		if ( ! $xml instanceof SimpleXMLElement || 'Error' !== $xml->getName() ) {
			return '';
		}

		return trim( (string) $xml->Message );
	}

	/**
	 * Safely parses an XML response body once without emitting PHP warnings or
	 * allowing network entity resolution.
	 */
	public function parseXml(): ?SimpleXMLElement {
		if ( $this->xmlAttempted ) {
			return $this->parsedXml;
		}

		$this->xmlAttempted = true;

		if ( ! function_exists( 'simplexml_load_string' ) ) {
			return null;
		}

		if ( '' === trim( $this->body ) || ! str_starts_with( ltrim( $this->body ), '<' ) ) {
			return null;
		}

		$previous = libxml_use_internal_errors( true );

		try {
			$xml             = simplexml_load_string( $this->body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA );
			$this->parsedXml = $xml instanceof SimpleXMLElement ? $xml : null;

			return $this->parsedXml;
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
	}
}

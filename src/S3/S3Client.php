<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\S3;

use Closure;
use RuntimeException;
use SimpleXMLElement;
use SplFileObject;
use Throwable;
use WP_Error;

/**
 * Zero-dependency S3 client built on WordPress's HTTP API and SigV4Signer.
 *
 * Supports single-part PutObject, bounded-memory Multipart Upload for large
 * files (including PHP stream wrappers), plain DeleteObject, ListObjectsV2
 * (`encoding-type=url`), and batch DeleteObjects. Re-signs each retry with a
 * fresh timestamp, verifies stream read completeness, strictly validates XML
 * responses, allowlists caller headers, and never sends `x-amz-acl`.
 */
final readonly class S3Client {

	private const int MAX_MULTIPART_PARTS = 10000;

	private const int MAX_BATCH_DELETE_KEYS = 1000;

	private const array RETRYABLE_HTTP_STATUSES = [ 408, 429, 500, 502, 503, 504 ];

	private const array RETRYABLE_S3_CODES = [ 'SlowDown', 'RequestTimeout', 'InternalError', 'ServiceUnavailable', 'OperationAborted' ];

	private const array ALLOWED_EXTRA_HEADERS = [
		'cache-control',
		'content-disposition',
		'content-encoding',
		'content-language',
		'expires',
		'x-amz-tagging',
		'x-amz-server-side-encryption-aws-kms-key-id',
		'x-amz-server-side-encryption-customer-algorithm',
		'x-amz-server-side-encryption-customer-key',
		'x-amz-server-side-encryption-customer-key-md5',
	];

	/** @param (Closure(): bool)|null $renewLease Guard each HTTP attempt and keep slow source reads alive. */
	public function __construct(
		public S3Credentials $credentials,
		private ?Closure $renewLease = null,
	) {
	}

	/**
	 * Builds a fresh client from the current filtered S3 credentials.
	 */
	public static function fromConfig(): self|WP_Error {
		$credentials = S3Credentials::fromConfig();

		return $credentials instanceof WP_Error ? $credentials : new self( $credentials );
	}

	/**
	 * Uploads a file from a local path or PHP stream wrapper (such as VIP File
	 * System), automatically switching to multipart upload above the configured
	 * threshold so memory usage stays bounded to one chunk.
	 *
	 * @param array<string, string>        $extra_headers
	 * @param null|callable(int): bool     $on_part_uploaded Heartbeat called after each multipart part; returning false aborts upload.
	 */
	public function putFile(
		string $key,
		string $local_path,
		string $content_type = 'application/octet-stream',
		array $extra_headers = [],
		?callable $on_part_uploaded = null,
	): S3Response|WP_Error {
		if ( @is_dir( $local_path ) ) {
			return new WP_Error(
				'file_is_directory',
				'Source path is a directory, not a file.',
				[ 'path' => $local_path, 's3_key' => $key ]
			);
		}

		try {
			$file = new SplFileObject( $local_path, 'rb' );
		} catch ( RuntimeException $e ) {
			return new WP_Error(
				'file_unreadable',
				'Could not open source file for reading.',
				[ 'path' => $local_path, 's3_key' => $key, 'detail' => $e->getMessage() ]
			);
		}

		try {
			$expected_size = $this->streamSize( $file, $local_path );

			if ( null !== $expected_size && $expected_size > $this->credentials->multipartThreshold ) {
				return $this->putStreamMultipart( $key, $file, $content_type, $extra_headers, '', $expected_size, $on_part_uploaded );
			}

			// Bound the probe buffer for unknown-size streams to the smaller of
			// threshold and chunk size so large thresholds never buffer unbounded RAM.
			$probe_limit = $expected_size ?? min( $this->credentials->multipartThreshold, $this->credentials->multipartChunkSize );

			$initial = $this->readExactBytes( $file, $probe_limit + 1 );

			if ( $initial instanceof WP_Error ) {
				return $initial;
			}

			if ( null === $expected_size && strlen( $initial ) > $probe_limit ) {
				return $this->putStreamMultipart( $key, $file, $content_type, $extra_headers, $initial, null, $on_part_uploaded );
			}

			if ( null !== $expected_size && strlen( $initial ) !== $expected_size ) {
				return new WP_Error(
					strlen( $initial ) > $expected_size ? 'file_size_mismatch' : 'file_truncated',
					sprintf( 'Read %d bytes from source file, expected %d.', strlen( $initial ), $expected_size ),
					[ 'path' => $local_path, 's3_key' => $key ]
				);
			}

			return $this->putObject( $key, $initial, $content_type, $extra_headers );
		} finally {
			$file = null;
		}
	}

	/**
	 * Single-part PutObject.
	 *
	 * @param array<string, string> $extra_headers
	 */
	public function putObject(
		string $key,
		string $body,
		string $content_type = 'application/octet-stream',
		array $extra_headers = [],
	): S3Response|WP_Error {
		$headers                   = $this->objectHeaders( $content_type, $extra_headers );
		$headers['content-length'] = (string) strlen( $body );
		$sha256                    = hash( 'sha256', $body );

		$response = $this->sendSigned(
			fn (): S3Request => SigV4Signer::sign(
				credentials: $this->credentials,
				method: 'PUT',
				key: $key,
				headers: $headers,
				body: $body,
				payload_hash: $sha256,
			)
		);

		return $response instanceof WP_Error ? $response : $response->withPayload( strlen( $body ), $sha256 );
	}

	/**
	 * Plain DeleteObject (no VersionId). On a versioned bucket, S3 writes a
	 * delete marker and retains the object data as a noncurrent version.
	 */
	public function deleteObject( string $key ): S3Response|WP_Error {
		return $this->sendSigned(
			fn (): S3Request => SigV4Signer::sign(
				credentials: $this->credentials,
				method: 'DELETE',
				key: $key,
			)
		);
	}

	/**
	 * Lists keys under a prefix using ListObjectsV2 (`list-type=2`, `encoding-type=url`).
	 *
	 * @return array{keys: list<string>, is_truncated: bool, next_continuation_token: ?string}|WP_Error
	 */
	public function listObjectsV2( string $prefix, ?string $continuation_token = null, int $max_keys = 1000 ): array|WP_Error {
		$query = [
			'encoding-type' => 'url',
			'list-type'     => '2',
			'max-keys'      => (string) max( 1, min( 1000, $max_keys ) ),
			'prefix'        => $prefix,
		];

		if ( null !== $continuation_token && '' !== $continuation_token ) {
			$query['continuation-token'] = $continuation_token;
		}

		$response = $this->sendSigned(
			fn (): S3Request => SigV4Signer::sign( credentials: $this->credentials, method: 'GET', query: $query )
		);

		if ( $response instanceof WP_Error ) {
			return $response;
		}

		$xml = $response->parseXml();

		if ( ! $xml instanceof SimpleXMLElement || 'ListBucketResult' !== $xml->getName() ) {
			return new WP_Error( 's3_invalid_xml', 'S3 ListObjectsV2 returned invalid XML.', [ 'status' => $response->statusCode ] );
		}

		$url_encoded = 'url' === strtolower( trim( (string) $xml->EncodingType ) );
		$keys        = [];

		foreach ( $xml->Contents as $content ) {
			$raw_key  = (string) $content->Key;
			$item_key = $url_encoded ? urldecode( $raw_key ) : $raw_key;
			if ( '' !== $item_key ) {
				$keys[] = $item_key;
			}
		}

		$is_truncated = 'true' === strtolower( trim( (string) $xml->IsTruncated ) );
		$raw_token    = trim( (string) $xml->NextContinuationToken );
		$next_token   = '' !== $raw_token ? ( $url_encoded ? urldecode( $raw_token ) : $raw_token ) : null;

		return [
			'keys'                    => $keys,
			'is_truncated'            => $is_truncated,
			'next_continuation_token' => $next_token,
		];
	}

	/**
	 * Batch plain-deletes up to 1,000 keys per call via `POST /?delete` (requires
	 * only `s3:DeleteObject`; omits `<VersionId>` so versioned buckets write
	 * delete markers). Requires a valid `<DeleteResult>` XML response.
	 *
	 * If a later chunk fails after earlier chunks succeeded, returns a WP_Error
	 * whose error data includes `'deleted' => $deleted` so callers can credit
	 * confirmed deletions against their delete cap.
	 *
	 * @param list<string> $keys
	 *
	 * @return array{deleted: int, errors: list<array{key: string, code: string, message: string}>}|WP_Error
	 */
	public function deleteObjects( array $keys ): array|WP_Error {
		if ( [] === $keys ) {
			return [
				'deleted' => 0,
				'errors'  => [],
			];
		}

		$deleted = 0;
		$errors  = [];

		foreach ( array_chunk( $keys, self::MAX_BATCH_DELETE_KEYS ) as $chunk ) {
			$xml_parts = [ '<?xml version="1.0" encoding="UTF-8"?><Delete><Quiet>true</Quiet>' ];

			foreach ( $chunk as $key ) {
				$escaped     = str_replace( "\r", '&#13;', htmlspecialchars( $key, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) );
				$xml_parts[] = "<Object><Key>{$escaped}</Key></Object>";
			}

			$xml_parts[] = '</Delete>';
			$body        = implode( '', $xml_parts );
			$headers     = [
				'content-type'   => 'application/xml',
				'content-length' => (string) strlen( $body ),
				'content-md5'    => base64_encode( md5( $body, true ) ),
			];

			$response = $this->sendSigned(
				fn (): S3Request => SigV4Signer::sign(
					credentials: $this->credentials,
					method: 'POST',
					query: [ 'delete' => '' ],
					headers: $headers,
					body: $body,
				)
			);

			if ( $response instanceof WP_Error ) {
				$data            = is_array( $response->get_error_data() ) ? $response->get_error_data() : [];
				$data['deleted'] = $deleted;

				return new WP_Error( (string) $response->get_error_code(), $response->get_error_message(), $data );
			}

			$xml = $response->parseXml();

			if ( ! $xml instanceof SimpleXMLElement || 'DeleteResult' !== $xml->getName() ) {
				return new WP_Error(
					's3_invalid_xml',
					'S3 DeleteObjects returned an invalid or truncated response.',
					[ 'status' => $response->statusCode, 'deleted' => $deleted ]
				);
			}

			$chunk_errors = [];

			foreach ( $xml->Error as $err ) {
				$chunk_errors[] = [
					'key'     => (string) $err->Key,
					'code'    => (string) $err->Code,
					'message' => (string) $err->Message,
				];
			}

			$deleted += count( $chunk ) - count( $chunk_errors );
			$errors   = [ ...$errors, ...$chunk_errors ];
		}

		return [
			'deleted' => $deleted,
			'errors'  => $errors,
		];
	}

	/**
	 * Executes an already-signed S3Request with inline retries.
	 */
	public function send( S3Request $request ): S3Response|WP_Error {
		return $this->sendSigned( static fn (): S3Request => $request );
	}

	/**
	 * Builds and sends a freshly signed S3Request on every attempt, retrying
	 * transient transport, throttling, 5xx, and 200-with-retryable-XML-Error
	 * responses while failing fast on permanent 4xx errors.
	 *
	 * @param callable(): S3Request $request_factory
	 */
	private function sendSigned( callable $request_factory, bool $inspect_200_xml_error = false ): S3Response|WP_Error {
		$max_attempts = 1 + max( 0, $this->credentials->httpMaxRetries );

		for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
			$request = $request_factory();
			if ( $this->renewLease instanceof Closure && ! ( $this->renewLease )() ) {
				return new WP_Error( 'lease_lost', 'Stopped S3 request because the worker lease was lost.' );
			}

			$result = $this->executeOnce( $request, $attempt );

			if ( $result instanceof S3Response && $result->isSuccess() ) {
				if ( ! $inspect_200_xml_error ) {
					return $result;
				}

				$embedded_code = $result->s3ErrorCode();

				if ( '' === $embedded_code ) {
					return $result;
				}

				$is_retryable = in_array( $embedded_code, self::RETRYABLE_S3_CODES, true );
				$error        = new WP_Error(
					's3_' . strtolower( $embedded_code ),
					'' !== $result->s3ErrorMessage() ? $result->s3ErrorMessage() : 'S3 returned an embedded XML error.',
					[
						'status'  => $result->statusCode,
						's3_code' => $embedded_code,
						'method'  => $request->method,
						'headers' => $request->redactedHeaders(),
					]
				);

				if ( ! $is_retryable || $attempt >= $max_attempts ) {
					return $error;
				}

				$this->backoff( $attempt, null );
				continue;
			}

			$is_retryable = false;
			$retry_after  = null;

			if ( $result instanceof WP_Error ) {
				$is_retryable = true;
				$error        = $result;
			} else {
				$s3_code      = $result->s3ErrorCode();
				$s3_message   = $result->s3ErrorMessage();
				$is_retryable = in_array( $result->statusCode, self::RETRYABLE_HTTP_STATUSES, true )
					|| in_array( $s3_code, self::RETRYABLE_S3_CODES, true );
				$retry_after  = $this->parseRetryAfterSeconds( $result->header( 'retry-after' ) );

				$error = new WP_Error(
					'' !== $s3_code ? 's3_' . strtolower( $s3_code ) : 's3_http_' . $result->statusCode,
					'' !== $s3_message ? $s3_message : sprintf( 'S3 request failed with HTTP %d.', $result->statusCode ),
					[
						'status'  => $result->statusCode,
						's3_code' => $s3_code,
						'method'  => $request->method,
						'headers' => $request->redactedHeaders(),
					]
				);
			}

			if ( ! $is_retryable || $attempt >= $max_attempts ) {
				return $error;
			}

			$this->backoff( $attempt, $retry_after );
		}

		return new WP_Error( 's3_request_failed', 'S3 request failed.' );
	}

	/**
	 * Streams an open file object to S3 via Multipart Upload, verifying total
	 * bytes sent against expected size and aborting cleanly on any error or lost lease.
	 *
	 * @param array<string, string>    $extra_headers
	 * @param null|callable(int): bool $on_part_uploaded
	 */
	private function putStreamMultipart(
		string $key,
		SplFileObject $file,
		string $content_type,
		array $extra_headers,
		string $buffer = '',
		?int $expected_size = null,
		?callable $on_part_uploaded = null,
	): S3Response|WP_Error {
		$chunk_size = max( 1, $this->credentials->multipartChunkSize );

		// Pre-check 10,000-part S3 limit before initiating an upload when size is known.
		if ( null !== $expected_size && $expected_size > $chunk_size * self::MAX_MULTIPART_PARTS ) {
			return new WP_Error(
				's3_multipart_too_many_parts',
				'File exceeds S3 maximum of 10,000 multipart upload parts; increase multipart_chunk_size.',
				[ 's3_key' => $key, 'size' => $expected_size, 'chunk_size' => $chunk_size ]
			);
		}

		$upload_id = $this->createMultipartUpload( $key, $content_type, $extra_headers );

		if ( $upload_id instanceof WP_Error ) {
			return $upload_id;
		}

		$parts       = [];
		$part_number = 0;
		$total_sent  = 0;
		$digest      = hash_init( 'sha256' );

		try {
			while ( true ) {
				if ( strlen( $buffer ) < $chunk_size && ! $file->eof() ) {
					$needed = $chunk_size - strlen( $buffer );
					if ( null !== $expected_size ) {
						$needed = min( $needed, $expected_size - $total_sent + 1 );
					}
					$read   = $this->readExactBytes( $file, $needed );

					if ( $read instanceof WP_Error ) {
						$this->abortMultipartUpload( $key, $upload_id );

						return $read;
					}

					$buffer .= $read;
				}

				if ( '' === $buffer ) {
					break;
				}

				if ( null !== $expected_size && $total_sent + strlen( $buffer ) > $expected_size ) {
					$this->abortMultipartUpload( $key, $upload_id );

					return new WP_Error( 'file_size_mismatch', 'Source file exceeded its reported size.', [ 's3_key' => $key ] );
				}

				$chunk  = substr( $buffer, 0, $chunk_size );
				$buffer = substr( $buffer, strlen( $chunk ) );
				$part_number++;

				if ( $part_number > self::MAX_MULTIPART_PARTS ) {
					$this->abortMultipartUpload( $key, $upload_id );

					return new WP_Error(
						's3_multipart_too_many_parts',
						'File exceeds S3 maximum of 10,000 multipart upload parts; increase multipart_chunk_size.',
						[ 's3_key' => $key ]
					);
				}

				$etag = $this->uploadPart( $key, $upload_id, $part_number, $chunk );

				if ( $etag instanceof WP_Error ) {
					$this->abortMultipartUpload( $key, $upload_id );

					return $etag;
				}

				// Only accepted parts enter the whole-object digest, once and in order.
				hash_update( $digest, $chunk );
				$total_sent += strlen( $chunk );
				$parts[]     = [
					'part_number' => $part_number,
					'etag'        => $etag,
				];

				if ( null !== $on_part_uploaded && ! $on_part_uploaded( $part_number ) ) {
					$this->abortMultipartUpload( $key, $upload_id );

					return new WP_Error(
						'lease_lost',
						'Stopped multipart upload because worker lease was lost.',
						[ 's3_key' => $key, 'part_number' => $part_number ]
					);
				}
			}

			if ( null !== $expected_size && $total_sent !== $expected_size ) {
				$this->abortMultipartUpload( $key, $upload_id );

				return new WP_Error(
					'file_truncated',
					sprintf( 'Uploaded %d bytes from source file, expected %d.', $total_sent, $expected_size ),
					[ 's3_key' => $key ]
				);
			}

			$completed = $this->completeMultipartUpload( $key, $upload_id, $parts );

			if ( $completed instanceof WP_Error ) {
				$this->abortMultipartUpload( $key, $upload_id );

				return $completed;
			}

			return $completed->withPayload( $total_sent, hash_final( $digest ) );
		} catch ( Throwable $e ) {
			$this->abortMultipartUpload( $key, $upload_id );

			return new WP_Error( 's3_multipart_exception', $e->getMessage(), [ 's3_key' => $key ] );
		}
	}

	/**
	 * @param array<string, string> $extra_headers
	 */
	private function createMultipartUpload( string $key, string $content_type, array $extra_headers ): string|WP_Error {
		$headers  = $this->objectHeaders( $content_type, $extra_headers );
		$response = $this->sendSigned(
			fn (): S3Request => SigV4Signer::sign(
				credentials: $this->credentials,
				method: 'POST',
				key: $key,
				query: [ 'uploads' => '' ],
				headers: $headers,
			)
		);

		if ( $response instanceof WP_Error ) {
			return $response;
		}

		$xml       = $response->parseXml();
		$upload_id = $xml instanceof SimpleXMLElement && 'InitiateMultipartUploadResult' === $xml->getName()
			? trim( (string) $xml->UploadId )
			: '';

		if ( '' === $upload_id ) {
			return new WP_Error( 's3_multipart_init_failed', 'S3 CreateMultipartUpload response did not include an UploadId.' );
		}

		return $upload_id;
	}

	private function uploadPart( string $key, string $upload_id, int $part_number, string $chunk ): string|WP_Error {
		$sha256   = hash( 'sha256', $chunk );
		$response = $this->sendSigned(
			fn (): S3Request => SigV4Signer::sign(
				credentials: $this->credentials,
				method: 'PUT',
				key: $key,
				query: [
					'partNumber' => (string) $part_number,
					'uploadId'   => $upload_id,
				],
				headers: [
					'content-length' => (string) strlen( $chunk ),
				],
				body: $chunk,
				payload_hash: $sha256,
			)
		);

		if ( $response instanceof WP_Error ) {
			return $response;
		}

		$etag = $response->etag();

		if ( '' === $etag ) {
			return new WP_Error(
				's3_missing_part_etag',
				sprintf( 'S3 UploadPart %d response did not include an ETag header.', $part_number )
			);
		}

		return $etag;
	}

	/**
	 * @param list<array{part_number: int, etag: string}> $parts
	 */
	private function completeMultipartUpload( string $key, string $upload_id, array $parts ): S3Response|WP_Error {
		$xml_parts = [ '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUpload>' ];

		foreach ( $parts as $part ) {
			$escaped_etag = htmlspecialchars( $part['etag'], ENT_XML1 | ENT_QUOTES, 'UTF-8' );
			$xml_parts[]  = sprintf( '<Part><PartNumber>%d</PartNumber><ETag>"%s"</ETag></Part>', $part['part_number'], $escaped_etag );
		}

		$xml_parts[] = '</CompleteMultipartUpload>';
		$body        = implode( '', $xml_parts );

		$response = $this->sendSigned(
			fn (): S3Request => SigV4Signer::sign(
				credentials: $this->credentials,
				method: 'POST',
				key: $key,
				query: [ 'uploadId' => $upload_id ],
				headers: [
					'content-type'   => 'application/xml',
					'content-length' => (string) strlen( $body ),
				],
				body: $body,
			),
			inspect_200_xml_error: true,
		);

		if ( $response instanceof WP_Error ) {
			return $response;
		}

		$xml = $response->parseXml();

		if ( ! $xml instanceof SimpleXMLElement || 'CompleteMultipartUploadResult' !== $xml->getName()
			|| isset( $xml->Error ) || '' === $response->etag() ) {
			return new WP_Error(
				's3_invalid_xml',
				'S3 CompleteMultipartUpload did not return a valid CompleteMultipartUploadResult.',
				[ 'status' => $response->statusCode ]
			);
		}

		return $response;
	}

	private function abortMultipartUpload( string $key, string $upload_id ): void {
		// Only this worker's unfinished upload ID may be aborted after lease loss.
		$cleanup = new self( $this->credentials );
		$cleanup->sendSigned(
			fn (): S3Request => SigV4Signer::sign(
				credentials: $this->credentials,
				method: 'DELETE',
				key: $key,
				query: [ 'uploadId' => $upload_id ],
			)
		);
	}

	/**
	 * Builds object headers, allowing only safe metadata/storage headers from
	 * callers so ACLs, grants, redirects, and framing headers cannot be injected.
	 *
	 * @param array<string, string> $extra_headers
	 *
	 * @return array<string, string>
	 */
	private function objectHeaders( string $content_type, array $extra_headers ): array {
		$headers = [
			'content-type' => '' !== trim( $content_type ) ? trim( $content_type ) : 'application/octet-stream',
		];

		if ( '' !== $this->credentials->storageClass ) {
			$headers['x-amz-storage-class'] = $this->credentials->storageClass;
		}

		if ( '' !== $this->credentials->serverSideEncryption ) {
			$headers['x-amz-server-side-encryption'] = $this->credentials->serverSideEncryption;
		}

		foreach ( $extra_headers as $name => $value ) {
			$lower = strtolower( trim( str_replace( [ "\r", "\n", "\0" ], '', $name ) ) );

			if ( '' === $lower ) {
				continue;
			}

			$allowed = str_starts_with( $lower, 'x-amz-meta-' ) || in_array( $lower, self::ALLOWED_EXTRA_HEADERS, true );

			if ( ! $allowed ) {
				continue;
			}

			$headers[ $lower ] = $value;
		}

		return $headers;
	}

	private function executeOnce( S3Request $request, int $attempt ): S3Response|WP_Error {
		$pre = apply_filters( 'pv/ms-offsite-backups/s3_pre_http_request', null, $request, $attempt );

		if ( $pre instanceof S3Response || $pre instanceof WP_Error ) {
			return $pre;
		}

		$raw = wp_remote_request(
			$request->url,
			[
				'method'      => $request->method,
				'headers'     => $request->headers,
				'body'        => $request->body,
				'timeout'     => $request->timeout,
				'redirection' => 0,
				'blocking'    => true,
				'decompress'  => false,
			]
		);

		if ( $raw instanceof WP_Error ) {
			return new WP_Error(
				's3_transport_error',
				$raw->get_error_message(),
				[ 'code' => $raw->get_error_code(), 'method' => $request->method ]
			);
		}

		$status_code = (int) wp_remote_retrieve_response_code( $raw );
		$raw_headers = wp_remote_retrieve_headers( $raw );
		$headers     = [];

		foreach ( $raw_headers as $name => $value ) {
			$lower = strtolower( (string) $name );
			if ( is_array( $value ) ) {
				$parts = [];
				foreach ( $value as $entry ) {
					if ( is_scalar( $entry ) ) {
						$parts[] = (string) $entry;
					}
				}
				$headers[ $lower ] = implode( ', ', $parts );
			} elseif ( is_scalar( $value ) ) {
				$headers[ $lower ] = (string) $value;
			}
		}

		return new S3Response(
			statusCode: $status_code,
			headers: $headers,
			body: wp_remote_retrieve_body( $raw ),
		);
	}

	private function backoff( int $attempt, ?int $retry_after_seconds ): void {
		$base_ms  = null !== $retry_after_seconds
			? min( 10000, max( 100, $retry_after_seconds * 1000 ) )
			: min( 5000, 250 * ( 2 ** ( $attempt - 1 ) ) + random_int( 0, 150 ) );
		$filtered = apply_filters( 'pv/ms-offsite-backups/s3_retry_delay_ms', $base_ms, $attempt );
		$delay_ms = is_int( $filtered ) ? max( 0, $filtered ) : $base_ms;

		if ( $delay_ms > 0 ) {
			usleep( $delay_ms * 1000 );
		}
	}

	private function parseRetryAfterSeconds( string $header ): ?int {
		$trimmed = trim( $header );

		if ( '' === $trimmed ) {
			return null;
		}

		if ( ctype_digit( $trimmed ) ) {
			return (int) $trimmed;
		}

		$timestamp = strtotime( $trimmed );

		return false !== $timestamp ? max( 0, $timestamp - time() ) : null;
	}

	/**
	 * Reads up to `$bytes` bytes from a file object, looping past short reads
	 * and failing explicitly on read errors or stalled reads before EOF so
	 * partial files are never uploaded as complete.
	 */
	private function readExactBytes( SplFileObject $file, int $bytes ): string|WP_Error {
		$buffer         = '';
		$empty_reads    = 0;
		$last_heartbeat = time();

		while ( strlen( $buffer ) < $bytes && ! $file->eof() ) {
			$chunk = $file->fread( max( 1, min( 65536, $bytes - strlen( $buffer ) ) ) );

			if ( false === $chunk ) {
				return new WP_Error( 'file_read_error', 'Failed reading bytes from source file stream.' );
			}

			if ( '' === $chunk ) {
				if ( $file->eof() ) {
					break;
				}
				$empty_reads++;
				if ( $empty_reads >= 3 ) {
					return new WP_Error( 'file_read_error', 'Source file stream returned empty reads before EOF.' );
				}
				continue;
			}

			$empty_reads = 0;
			$buffer     .= $chunk;

			// A stream can make steady progress for longer than one lease per
			// chunk. Renew on progress at most once per second, not per short read.
			if ( $this->renewLease instanceof Closure && time() !== $last_heartbeat ) {
				if ( ! ( $this->renewLease )() ) {
					return new WP_Error( 'lease_lost', 'Stopped reading the source because the worker lease was lost.' );
				}
				$last_heartbeat = time();
			}
		}

		return $buffer;
	}

	private function streamSize( SplFileObject $file, string $path ): ?int {
		try {
			$size = $this->reportedSize( $file->fstat() );

			if ( null !== $size ) {
				return $size;
			}
		} catch ( \RuntimeException ) {
			// Fall back to the wrapper's URL stat below.
		}

		return $this->reportedSize( @stat( $path ) );
	}

	/**
	 * Some stream wrappers return false or advertise a negative size.
	 *
	 * @param array{size: int}|false $stat
	 */
	private function reportedSize( array|false $stat ): ?int {
		return false !== $stat && $stat['size'] >= 0 ? $stat['size'] : null;
	}
}

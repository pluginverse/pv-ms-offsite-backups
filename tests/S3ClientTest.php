<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Tests;

use PV\MsOffsiteBackups\S3\S3Client;
use PV\MsOffsiteBackups\S3\S3Credentials;
use PV\MsOffsiteBackups\S3\S3Request;
use PV\MsOffsiteBackups\S3\S3Response;
use WP_Error;
use WP_UnitTestCase;

final class S3ClientTest extends WP_UnitTestCase {

	/** @var list<S3Request> */
	private array $requests = [];

	/** @var list<string> */
	private array $tempFiles = [];

	public function set_up(): void {
		parent::set_up();
		$this->requests  = [];
		$this->tempFiles = [];
		add_filter( 'pv/ms-offsite-backups/s3_retry_delay_ms', static fn (): int => 0 );
	}

	public function tear_down(): void {
		remove_all_filters( 'pv/ms-offsite-backups/s3_pre_http_request' );
		remove_all_filters( 'pv/ms-offsite-backups/s3_retry_delay_ms' );

		foreach ( $this->tempFiles as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}

		parent::tear_down();
	}

	public function test_single_part_put_sends_storage_class_sse_and_no_acl(): void {
		$path = $this->createTempFile( 'hello enterprise media backup' );

		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ): S3Response {
				unset( $pre );
				$this->requests[] = $request;

				return new S3Response( 200, [ 'etag' => '"abc123"' ], '' );
			},
			10,
			2
		);

		$client   = new S3Client( $this->credentials() );
		$response = $client->putFile(
			'wp-content/uploads/sites/4/2026/12/photo.jpg',
			$path,
			'image/jpeg',
			[
				'x-amz-meta-module' => 'native_media',
				'x-amz-acl'         => 'public-read', // Must be stripped.
			]
		);

		self::assertInstanceOf( S3Response::class, $response );
		self::assertSame( 'abc123', $response->etag() );
		self::assertCount( 1, $this->requests );

		$sent = $this->requests[0];
		self::assertSame( 'PUT', $sent->method );
		self::assertSame( 'GLACIER_IR', $sent->headers['x-amz-storage-class'] );
		self::assertSame( 'AES256', $sent->headers['x-amz-server-side-encryption'] );
		self::assertSame( 'image/jpeg', $sent->headers['content-type'] );
		self::assertSame( 'native_media', $sent->headers['x-amz-meta-module'] );
		self::assertArrayNotHasKey( 'x-amz-acl', $sent->headers );
		self::assertSame( 'hello enterprise media backup', $sent->body );
		self::assertNull( $response->versionId() );
		self::assertSame( strlen( $sent->body ), $response->sizeBytes );
		self::assertSame( hash( 'sha256', $sent->body ), $response->sha256 );
	}

	public function test_unversioned_responses_and_opaque_ids(): void {
		foreach ( [ [], [ 'X-Amz-Version-Id' => '' ], [ 'x-amz-version-id' => '  ' ], [ 'X-AMZ-VERSION-ID' => ' null ' ] ] as $headers ) {
			self::assertNull( new S3Response( 200, $headers, '' )->versionId() );
		}
		self::assertSame( '0', new S3Response( 200, [ 'X-Amz-Version-ID' => '0' ], '' )->versionId() );
	}

	public function test_known_file_at_chunk_limit_uses_one_put(): void {
		$client = new S3Client( $this->credentials( multipartThreshold: 100, multipartChunkSize: 5 ) );
		$this->mockMultipartRequests();
		$result = $client->putFile( 'small', $this->createTempFile( 'abcde' ) );

		self::assertInstanceOf( S3Response::class, $result );
		self::assertSame( [ 'PUT' ], array_column( $this->requests, 'method' ) );
		self::assertSame( 5, $result->sizeBytes );
		self::assertSame( hash( 'sha256', 'abcde' ), $result->sha256 );
	}

	/** @return array<string, array{bool}> */
	public static function streamSizes(): array {
		return [ 'unknown size' => [ false ], 'known size above chunk limit' => [ true ] ];
	}

	/** @dataProvider streamSizes */
	public function test_non_seekable_probe_and_retries_hash_only_the_accepted_payload( bool $known_size ): void {
		UploadStream::$bytes = "abc\0defghijkl";
		UploadStream::$size  = $known_size ? strlen( UploadStream::$bytes ) : null;
		$client = new S3Client( $this->credentials( multipartThreshold: 100, multipartChunkSize: 5 ) );
		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request, int $attempt ): S3Response {
				unset( $pre );
				$this->requests[] = $request;
				$headers = [ 'X-Amz-Version-Id' => 'ignored' ];
				if ( str_contains( $request->url, 'uploads=' ) ) {
					return new S3Response( 200, $headers, '<InitiateMultipartUploadResult><UploadId>id</UploadId></InitiateMultipartUploadResult>' );
				}
				if ( 'PUT' === $request->method ) {
					if ( 1 === $attempt && str_contains( $request->url, 'partNumber=2' ) ) {
						return new S3Response( 503, $headers, '' );
					}

					return new S3Response( 200, $headers + [ 'ETag' => '"part"' ], '' );
				}
				if ( 1 === $attempt ) {
					return new S3Response( 200, $headers, " \n<?xml version=\"1.0\"?><Error><Code>InternalError</Code></Error>" );
				}

				return new S3Response(
					200,
					[ 'x-AMZ-Version-Id' => 'Final+/=' ],
					'<CompleteMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><ETag>"opaque-3"</ETag></CompleteMultipartUploadResult>'
				);
			},
			10,
			3
		);

		stream_wrapper_register( 'pvstream', UploadStream::class );
		try {
			$result = $client->putFile( 'video', 'pvstream://video' );
		} finally {
			stream_wrapper_unregister( 'pvstream' );
		}

		self::assertInstanceOf( S3Response::class, $result );
		self::assertSame( [ 'POST', 'PUT', 'PUT', 'PUT', 'PUT', 'POST', 'POST' ], array_column( $this->requests, 'method' ) );
		$parts = array_slice( $this->requests, 1, 4 );
		self::assertSame( [ "abc\0d", 'efghi', 'efghi', 'jkl' ], array_column( $parts, 'body' ) );
		foreach ( $parts as $part ) {
			self::assertSame( hash( 'sha256', $part->body ), $part->headers['x-amz-content-sha256'] );
		}
		self::assertSame( 'Final+/=', $result->versionId() );
		self::assertSame( 'opaque-3', $result->etag() );
		self::assertSame( 13, $result->sizeBytes );
		self::assertSame( hash( 'sha256', UploadStream::$bytes ), $result->sha256 );
	}

	public function test_steady_progress_renews_the_lease_before_the_first_http_attempt(): void {
		UploadStream::$bytes          = 'abcdefghi';
		UploadStream::$size           = null;
		UploadStream::$slowReadOffset = 0;
		$renewals = 0;
		$client = new S3Client( $this->credentials(), static function () use ( &$renewals ): bool {
			$renewals++;
			return true;
		} );
		$before_put = 0;
		add_filter( 'pv/ms-offsite-backups/s3_pre_http_request', static function () use ( &$renewals, &$before_put ): S3Response {
			$before_put = $renewals;
			return new S3Response( 200, [], '' );
		} );

		stream_wrapper_register( 'pvstream', UploadStream::class );
		try {
			$result = $client->putFile( 'slow', 'pvstream://slow' );
		} finally {
			stream_wrapper_unregister( 'pvstream' );
			UploadStream::$slowReadOffset = null;
		}

		self::assertInstanceOf( S3Response::class, $result );
		// At least one renewal during the probe and one immediately before PUT.
		self::assertGreaterThanOrEqual( 2, $before_put );
		self::assertSame( hash( 'sha256', UploadStream::$bytes ), $result->sha256 );
	}

	/** @return array<string, array{?int, int, list<string>}> */
	public static function slowReadFailures(): array {
		return [
			'initial probe'   => [ null, 0, [] ],
			'first part'      => [ 12, 0, [ 'POST', 'DELETE' ] ],
			'after the probe' => [ null, 6, [ 'POST', 'PUT', 'DELETE' ] ],
		];
	}

	/**
	 * @dataProvider slowReadFailures
	 * @param list<string> $methods
	 */
	public function test_read_heartbeat_failure_stops_upload( ?int $size, int $offset, array $methods ): void {
		UploadStream::$bytes          = 'abcdefghijkl';
		UploadStream::$size           = $size;
		UploadStream::$slowReadOffset = $offset;
		$client = new S3Client(
			$this->credentials( multipartThreshold: 5, multipartChunkSize: 5 ),
			static fn (): bool => null !== UploadStream::$slowReadOffset,
		);
		$this->mockMultipartRequests();

		stream_wrapper_register( 'pvstream', UploadStream::class );
		try {
			$result = $client->putFile( 'slow', 'pvstream://interrupted' );
		} finally {
			stream_wrapper_unregister( 'pvstream' );
			UploadStream::$slowReadOffset = null;
		}

		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 'lease_lost', $result->get_error_code() );
		// Distinguish the failed read heartbeat from a later pre-request check.
		self::assertStringContainsString( 'reading the source', $result->get_error_message() );
		self::assertSame( $methods, array_column( $this->requests, 'method' ) );
		if ( [] !== $methods ) {
			self::assertStringContainsString( 'uploadId=id', $this->requests[ count( $methods ) - 1 ]->url );
		}
	}

	public function test_incorrect_stream_lengths_never_put_or_complete(): void {
		$client = new S3Client( $this->credentials( multipartThreshold: 100, multipartChunkSize: 5 ) );
		$this->mockMultipartRequests();

		stream_wrapper_register( 'pvstream', UploadStream::class );
		try {
			foreach ( [ [ 4, 2 ], [ 5, 9 ], [ 11, 10 ], [ 10, 11 ] ] as [ $size, $actual ] ) {
				$this->requests      = [];
				UploadStream::$size  = $size;
				UploadStream::$bytes = str_repeat( 'x', $actual );
				$result = $client->putFile( 'video', "pvstream://file-{$size}" );
				self::assertInstanceOf( WP_Error::class, $result );
				self::assertSame( $size < $actual ? 'file_size_mismatch' : 'file_truncated', $result->get_error_code() );
				self::assertSame( $size > 5 ? [ 'POST', 'PUT', 'PUT', 'DELETE' ] : [], array_column( $this->requests, 'method' ) );
			}
		} finally {
			stream_wrapper_unregister( 'pvstream' );
		}
	}

	public function test_multipart_upload_sends_sse_and_storage_class_and_completes(): void {
		$payload = str_repeat( 'A', 1000 ) . str_repeat( 'B', 1000 ) . str_repeat( 'C', 500 );
		$path    = $this->createTempFile( $payload );

		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ): S3Response {
				unset( $pre );
				$this->requests[] = $request;

				if ( 'POST' === $request->method && str_contains( $request->url, 'uploads=' ) ) {
					return new S3Response(
						200,
						[],
						'<?xml version="1.0" encoding="UTF-8"?><InitiateMultipartUploadResult><UploadId>upload-xyz</UploadId></InitiateMultipartUploadResult>'
					);
				}

				if ( 'PUT' === $request->method ) {
					$part = count( $this->requests ) - 1;

					return new S3Response( 200, [ 'etag' => '"etag-part-' . $part . '"' ], '' );
				}

				return new S3Response(
					200,
					[ 'etag' => '"final-multipart-etag-3"' ],
					'<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUploadResult><ETag>"final-multipart-etag-3"</ETag></CompleteMultipartUploadResult>'
				);
			},
			10,
			2
		);

		$client   = new S3Client( $this->credentials( multipartThreshold: 1000, multipartChunkSize: 1000 ) );
		$response = $client->putFile( 'wp-content/uploads/sites/4/2026/12/video.mp4', $path, 'video/mp4' );

		self::assertInstanceOf( S3Response::class, $response );
		// 1 init + 3 parts + 1 complete = 5 requests.
		self::assertCount( 5, $this->requests );

		$init = $this->requests[0];
		self::assertSame( 'GLACIER_IR', $init->headers['x-amz-storage-class'] );
		self::assertSame( 'AES256', $init->headers['x-amz-server-side-encryption'] );
		self::assertSame( 'video/mp4', $init->headers['content-type'] );
		self::assertArrayNotHasKey( 'x-amz-acl', $init->headers );

		self::assertSame( 1000, strlen( $this->requests[1]->body ) );
		self::assertSame( 1000, strlen( $this->requests[2]->body ) );
		self::assertSame( 500, strlen( $this->requests[3]->body ) );

		$complete = $this->requests[4];
		self::assertStringContainsString( '<PartNumber>1</PartNumber><ETag>"etag-part-1"</ETag>', $complete->body );
		self::assertStringContainsString( '<PartNumber>3</PartNumber><ETag>"etag-part-3"</ETag>', $complete->body );
	}

	public function test_multipart_upload_aborts_on_part_failure(): void {
		$path = $this->createTempFile( str_repeat( 'X', 2500 ) );

		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ): S3Response {
				unset( $pre );
				$this->requests[] = $request;

				if ( 'POST' === $request->method && str_contains( $request->url, 'uploads=' ) ) {
					return new S3Response( 200, [], '<InitiateMultipartUploadResult><UploadId>abort-me</UploadId></InitiateMultipartUploadResult>' );
				}

				if ( 'PUT' === $request->method && str_contains( $request->url, 'partNumber=2' ) ) {
					return new S3Response( 403, [], '<Error><Code>AccessDenied</Code><Message>Denied</Message></Error>' );
				}

				return new S3Response( 200, [ 'etag' => '"p1"' ], '' );
			},
			10,
			2
		);

		$client = new S3Client( $this->credentials( multipartThreshold: 1000, multipartChunkSize: 1000, httpMaxRetries: 0 ) );
		$result = $client->putFile( 'wp-content/uploads/sites/4/2026/12/big.bin', $path );

		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 's3_accessdenied', $result->get_error_code() );

		// Last request must be AbortMultipartUpload (DELETE ?uploadId=abort-me).
		$last = end( $this->requests );
		self::assertInstanceOf( S3Request::class, $last );
		self::assertSame( 'DELETE', $last->method );
		self::assertStringContainsString( 'uploadId=abort-me', $last->url );
	}

	public function test_list_objects_v2_and_batch_delete_objects(): void {
		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ): S3Response {
				unset( $pre );
				$this->requests[] = $request;

				if ( 'GET' === $request->method ) {
					return new S3Response(
						200,
						[],
						'<?xml version="1.0" encoding="UTF-8"?>
						<ListBucketResult>
							<IsTruncated>true</IsTruncated>
							<NextContinuationToken>tok-2</NextContinuationToken>
							<Contents><Key>wp-content/uploads/sites/9/a.jpg</Key></Contents>
							<Contents><Key>wp-content/uploads/sites/9/b &amp; c.pdf</Key></Contents>
						</ListBucketResult>'
					);
				}

				return new S3Response( 200, [], '<?xml version="1.0" encoding="UTF-8"?><DeleteResult></DeleteResult>' );
			},
			10,
			2
		);

		$client = new S3Client( $this->credentials() );
		$page   = $client->listObjectsV2( 'wp-content/uploads/sites/9/' );

		self::assertIsArray( $page );
		self::assertTrue( $page['is_truncated'] );
		self::assertSame( 'tok-2', $page['next_continuation_token'] );
		self::assertSame(
			[
				'wp-content/uploads/sites/9/a.jpg',
				'wp-content/uploads/sites/9/b & c.pdf',
			],
			$page['keys']
		);

		$deleted = $client->deleteObjects( $page['keys'] );
		self::assertIsArray( $deleted );
		self::assertSame( 2, $deleted['deleted'] );
		self::assertSame( [], $deleted['errors'] );

		$delete_req = $this->requests[1];
		self::assertSame( 'POST', $delete_req->method );
		self::assertStringContainsString( '?delete=', $delete_req->url );
		self::assertArrayHasKey( 'content-md5', $delete_req->headers );
		self::assertStringContainsString( 'b &amp; c.pdf', $delete_req->body );
		self::assertStringNotContainsString( 'VersionId', $delete_req->body );
	}

	public function test_retries_transient_503_and_fails_fast_on_403(): void {
		$calls = 0;

		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			static function () use ( &$calls ): S3Response {
				$calls++;
				if ( $calls < 3 ) {
					return new S3Response( 503, [ 'x-amz-version-id' => 'ignore' ], '<Error><Code>SlowDown</Code><Message>Please reduce rate</Message></Error>' );
				}

				return new S3Response( 200, [ 'etag' => '"ok"' ], '' );
			}
		);

		$client = new S3Client( $this->credentials( httpMaxRetries: 2 ) );
		$ok     = $client->putObject( 'wp-content/uploads/a.txt', 'data', 'text/plain' );

		self::assertInstanceOf( S3Response::class, $ok );
		self::assertSame( 3, $calls );
		self::assertNull( $ok->versionId() );
		self::assertSame( 4, $ok->sizeBytes );
		self::assertSame( hash( 'sha256', 'data' ), $ok->sha256 );

		// Permanent 403 must NOT retry.
		remove_all_filters( 'pv/ms-offsite-backups/s3_pre_http_request' );
		$denied_calls = 0;

		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			static function () use ( &$denied_calls ): S3Response {
				$denied_calls++;

				return new S3Response( 403, [], '<Error><Code>AccessDenied</Code><Message>Forbidden</Message></Error>' );
			}
		);

		$denied = $client->putObject( 'wp-content/uploads/a.txt', 'data', 'text/plain' );

		self::assertInstanceOf( WP_Error::class, $denied );
		self::assertSame( 1, $denied_calls );
	}

	public function test_hardening_guards_directory_bad_xml_grants_and_wp_remote_request(): void {
		$client = new S3Client( $this->credentials( httpMaxRetries: 0 ) );

		// Directory path is refused instead of uploading a 0-byte object.
		$dir_result = $client->putFile( 'wp-content/uploads/dir', sys_get_temp_dir() );
		self::assertInstanceOf( WP_Error::class, $dir_result );
		self::assertSame( 'file_is_directory', $dir_result->get_error_code() );

		// Truncated / non-DeleteResult HTTP 200 fails instead of counting keys deleted.
		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			static fn (): S3Response => new S3Response( 200, [], 'truncated' )
		);
		$bad_delete = $client->deleteObjects( [ 'wp-content/uploads/sites/2/a.jpg' ] );
		self::assertInstanceOf( WP_Error::class, $bad_delete );
		self::assertSame( 's3_invalid_xml', $bad_delete->get_error_code() );

		// Header allowlist blocks x-amz-grant-* and content-md5 while keeping x-amz-meta-*,
		// and the real wp_remote_request path passes redirection=0 and timeout.
		remove_all_filters( 'pv/ms-offsite-backups/s3_pre_http_request' );
		$captured_args = [];

		add_filter(
			'pre_http_request',
			static function ( mixed $pre, array $args ) use ( &$captured_args ): array {
				unset( $pre );
				$captured_args = $args;

				return [
					'headers'  => [ 'etag' => '"via-wp-http"', 'X-AmZ-Version-Id' => 'wp-version' ],
					'body'     => '',
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				];
			},
			10,
			2
		);

		try {
			$res = $client->putObject(
				'wp-content/uploads/real-http.txt',
				'payload',
				'text/plain',
				[
					'x-amz-grant-read'  => 'uri="http://acs.amazonaws.com/groups/global/AllUsers"',
					'x-amz-meta-owner'  => 'pv',
					'x-amz-server-side-encryption-customer-key' => 'secret-base64-key',
				]
			);

			self::assertInstanceOf( S3Response::class, $res );
			self::assertSame( 'via-wp-http', $res->etag() );
			self::assertSame( 'wp-version', $res->versionId() );
			self::assertSame( 0, $captured_args['redirection'] ?? null );
			self::assertIsArray( $captured_args['headers'] ?? null );
			self::assertArrayNotHasKey( 'x-amz-grant-read', $captured_args['headers'] );
			self::assertSame( 'pv', $captured_args['headers']['x-amz-meta-owner'] ?? null );
		} finally {
			remove_all_filters( 'pre_http_request' );
		}

		// Customer encryption key is redacted in S3Request::redactedHeaders().
		$signed = \PV\MsOffsiteBackups\S3\SigV4Signer::sign(
			$this->credentials(),
			'PUT',
			'wp-content/uploads/a.txt',
			headers: [ 'x-amz-server-side-encryption-customer-key' => 'secret-base64-key' ]
		);
		self::assertSame( '[REDACTED]', $signed->redactedHeaders()['x-amz-server-side-encryption-customer-key'] );

		// Credentials refuse PHP serialization.
		$this->expectException( \LogicException::class );
		serialize( $this->credentials() );
	}

	private function mockMultipartRequests(): void {
		add_filter(
			'pv/ms-offsite-backups/s3_pre_http_request',
			function ( mixed $pre, S3Request $request ): S3Response {
				unset( $pre );
				$this->requests[] = $request;
				if ( str_contains( $request->url, 'uploads=' ) ) {
					return new S3Response( 200, [], '<InitiateMultipartUploadResult><UploadId>id</UploadId></InitiateMultipartUploadResult>' );
				}

				return new S3Response( 200, [ 'etag' => '"p"' ], '' );
			},
			10,
			2
		);
	}

	private function credentials(
		int $multipartThreshold = 5_242_880,
		int $multipartChunkSize = 5_242_880,
		int $httpMaxRetries = 2,
	): S3Credentials {
		return new S3Credentials(
			bucket: 'test-backup-bucket',
			region: 'us-east-1',
			accessKeyId: 'AKIAEXAMPLE',
			secretAccessKey: 'SECRETEXAMPLE',
			multipartThreshold: $multipartThreshold,
			multipartChunkSize: $multipartChunkSize,
			httpMaxRetries: $httpMaxRetries,
		);
	}

	private function createTempFile( string $contents ): string {
		$path = wp_tempnam( 'pv-s3-test' );
		file_put_contents( $path, $contents );
		$this->tempFiles[] = $path;

		return $path;
	}
}

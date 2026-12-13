<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Tests;

use PV\MsOffsiteBackups\Config;
use PV\MsOffsiteBackups\S3\S3Credentials;
use PV\MsOffsiteBackups\S3\SigV4Signer;
use WP_Error;
use WP_UnitTestCase;

final class SigV4SignerTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Config::reset();
	}

	public function tear_down(): void {
		remove_all_filters( 'pv/ms-offsite-backups/config' );
		remove_all_filters( 'pv/ms-offsite-backups/s3_credentials' );
		add_filter( 'pv/ms-offsite-backups/config', [ Config::class, 'defaults' ], 0 );
		Config::reset();
		parent::tear_down();
	}

	/**
	 * Verifies SigV4 signing against AWS's documented S3 PutObject test vector.
	 */
	public function test_aws_sigv4_put_object_vector(): void {
		$credentials = new S3Credentials(
			bucket: 'examplebucket',
			region: 'us-east-1',
			accessKeyId: 'AKIAIOSFODNN7EXAMPLE',
			secretAccessKey: 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
			endpoint: 'https://s3.amazonaws.com',
			usePathStyle: false,
		);

		$timestamp = gmmktime( 0, 0, 0, 5, 24, 2013 );
		self::assertIsInt( $timestamp );

		$request = SigV4Signer::sign(
			credentials: $credentials,
			method: 'PUT',
			key: 'test$file.text',
			headers: [
				'date'                => 'Fri, 24 May 2013 00:00:00 GMT',
				'x-amz-storage-class' => 'REDUCED_REDUNDANCY',
			],
			body: 'Welcome to Amazon S3.',
			timestamp: $timestamp,
		);

		self::assertSame( 'https://examplebucket.s3.amazonaws.com/test%24file.text', $request->url );
		self::assertSame(
			'44ce7dd67c959e0d3524ffac1771dfbba87d2b6b4b4e99e42034a8b803f8b072',
			$request->headers['x-amz-content-sha256']
		);
		self::assertSame(
			'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, SignedHeaders=date;host;x-amz-content-sha256;x-amz-date;x-amz-storage-class, Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd',
			$request->headers['authorization']
		);
	}

	/**
	 * Verifies SigV4 query parameter sorting and encoding against AWS's ListObjects test vector.
	 */
	public function test_aws_sigv4_get_bucket_list_vector(): void {
		$credentials = new S3Credentials(
			bucket: 'examplebucket',
			region: 'us-east-1',
			accessKeyId: 'AKIAIOSFODNN7EXAMPLE',
			secretAccessKey: 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
			endpoint: 'https://s3.amazonaws.com',
			usePathStyle: false,
		);

		$timestamp = gmmktime( 0, 0, 0, 5, 24, 2013 );
		self::assertIsInt( $timestamp );

		$request = SigV4Signer::sign(
			credentials: $credentials,
			method: 'GET',
			key: '',
			query: [
				'prefix'    => 'J',
				'max-keys'  => '2',
				'lifecycle' => '',
			],
			timestamp: $timestamp,
		);

		self::assertSame(
			'https://examplebucket.s3.amazonaws.com/?lifecycle=&max-keys=2&prefix=J',
			$request->url
		);
		self::assertStringContainsString(
			'SignedHeaders=host;x-amz-content-sha256;x-amz-date',
			$request->headers['authorization']
		);
	}

	public function test_dotted_bucket_automatically_uses_path_style_and_includes_session_token(): void {
		$credentials = new S3Credentials(
			bucket: 'my.dotted.bucket',
			region: 'us-west-2',
			accessKeyId: 'ASIAEXAMPLE',
			secretAccessKey: 'secret-key',
			sessionToken: 'sts-session-token-123',
		);

		$request = SigV4Signer::sign(
			credentials: $credentials,
			method: 'PUT',
			key: 'wp-content/uploads/sites/5/my photo (1).jpg',
			body: 'abc',
			timestamp: 1700000000,
		);

		self::assertSame(
			'https://s3.us-west-2.amazonaws.com/my.dotted.bucket/wp-content/uploads/sites/5/my%20photo%20%281%29.jpg',
			$request->url
		);
		self::assertSame( 'sts-session-token-123', $request->headers['x-amz-security-token'] );
		self::assertStringContainsString( 'x-amz-security-token', $request->headers['authorization'] );

		$redacted = $request->redactedHeaders();
		self::assertSame( '[REDACTED]', $redacted['authorization'] );
		self::assertSame( '[REDACTED]', $redacted['x-amz-security-token'] );
	}

	public function test_custom_endpoint_with_port_and_path_style(): void {
		$credentials = new S3Credentials(
			bucket: 'local-backups',
			region: 'us-east-1',
			accessKeyId: 'minioadmin',
			secretAccessKey: 'minioadmin',
			endpoint: 'http://localhost:9000',
			usePathStyle: true,
		);

		$request = SigV4Signer::sign(
			credentials: $credentials,
			method: 'DELETE',
			key: 'wp-content/uploads/sites/7/file.png',
			timestamp: 1700000000,
		);

		self::assertSame( 'http://localhost:9000/local-backups/wp-content/uploads/sites/7/file.png', $request->url );
		self::assertSame( 'localhost:9000', $request->headers['host'] );
	}

	public function test_credentials_from_filter_validate_and_redact_debug_info(): void {
		$missing = S3Credentials::fromConfig();
		self::assertInstanceOf( WP_Error::class, $missing );
		self::assertSame( 's3_misconfigured', $missing->get_error_code() );

		add_filter(
			'pv/ms-offsite-backups/s3_credentials',
			static fn ( array $creds ): array => [
				'bucket'            => 'enterprise-media-backups',
				'region'            => 'us-east-2',
				'access_key_id'     => 'AKIA123456',
				'secret_access_key' => 'super-secret-value',
				'session_token'     => 'secret-sts-token',
			] + $creds
		);

		$creds = S3Credentials::fromConfig();
		self::assertInstanceOf( S3Credentials::class, $creds );
		self::assertSame( 'GLACIER_IR', $creds->storageClass );
		self::assertSame( 'AES256', $creds->serverSideEncryption );

		$debug = $creds->__debugInfo();
		self::assertSame( '[REDACTED]', $debug['secretAccessKey'] );
		self::assertSame( '[REDACTED]', $debug['sessionToken'] );
	}
}

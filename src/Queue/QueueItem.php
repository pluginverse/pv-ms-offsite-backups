<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Queue;

/**
 * Immutable representation of one row in the shared backup queue table.
 */
final readonly class QueueItem {

	public function __construct(
		public int $id,
		public int $blogId,
		public Operation $operation,
		public string $module,
		public string $objectRef,
		public string $relativePath,
		public string $s3Key,
		public QueueStatus $status,
		public int $attempts,
		public string $lastErrorCode,
		public string $lastErrorMessage,
		public string $leaseToken,
		public ?string $leaseUntilGmt,
		public string $createdGmt,
		public string $updatedGmt,
	) {
	}

	/**
	 * Hydrates a QueueItem from a `$wpdb` ARRAY_A row, returning null if required
	 * fields are missing or invalid.
	 *
	 * @param array<mixed> $row
	 */
	public static function fromRow( array $row ): ?self {
		$id        = isset( $row['id'] ) && is_numeric( $row['id'] ) ? (int) $row['id'] : 0;
		$blog_id   = isset( $row['blog_id'] ) && is_numeric( $row['blog_id'] ) ? (int) $row['blog_id'] : 0;
		$operation = Operation::fromMixed( $row['operation'] ?? null );
		$status    = isset( $row['status'] ) && is_string( $row['status'] ) ? QueueStatus::tryFrom( $row['status'] ) : null;

		if ( $id <= 0 || $blog_id <= 0 || ! $operation instanceof Operation || ! $status instanceof QueueStatus ) {
			return null;
		}

		$lease_until = $row['lease_until_gmt'] ?? null;

		return new self(
			id: $id,
			blogId: $blog_id,
			operation: $operation,
			module: isset( $row['module'] ) && is_string( $row['module'] ) ? $row['module'] : '',
			objectRef: isset( $row['object_ref'] ) && is_string( $row['object_ref'] ) ? $row['object_ref'] : '',
			relativePath: isset( $row['relative_path'] ) && is_string( $row['relative_path'] ) ? $row['relative_path'] : '',
			s3Key: isset( $row['s3_key'] ) && is_string( $row['s3_key'] ) ? $row['s3_key'] : '',
			status: $status,
			attempts: isset( $row['attempts'] ) && is_numeric( $row['attempts'] ) ? max( 0, (int) $row['attempts'] ) : 0,
			lastErrorCode: isset( $row['last_error_code'] ) && is_string( $row['last_error_code'] ) ? $row['last_error_code'] : '',
			lastErrorMessage: isset( $row['last_error_message'] ) && is_string( $row['last_error_message'] ) ? $row['last_error_message'] : '',
			leaseToken: isset( $row['lease_token'] ) && is_string( $row['lease_token'] ) ? $row['lease_token'] : '',
			leaseUntilGmt: is_string( $lease_until ) && '' !== $lease_until ? $lease_until : null,
			createdGmt: isset( $row['created_gmt'] ) && is_string( $row['created_gmt'] ) ? $row['created_gmt'] : '',
			updatedGmt: isset( $row['updated_gmt'] ) && is_string( $row['updated_gmt'] ) ? $row['updated_gmt'] : '',
		);
	}

	/**
	 * Plain array representation for CLI tables, logging, and hook consumers.
	 *
	 * @return array{
	 *     id: int,
	 *     blog_id: int,
	 *     operation: string,
	 *     module: string,
	 *     object_ref: string,
	 *     relative_path: string,
	 *     s3_key: string,
	 *     status: string,
	 *     attempts: int,
	 *     last_error_code: string,
	 *     last_error_message: string,
	 *     lease_until_gmt: ?string,
	 *     created_gmt: string,
	 *     updated_gmt: string,
	 * }
	 */
	public function toArray(): array {
		return [
			'id'                 => $this->id,
			'blog_id'            => $this->blogId,
			'operation'          => $this->operation->value,
			'module'             => $this->module,
			'object_ref'         => $this->objectRef,
			'relative_path'      => $this->relativePath,
			's3_key'             => $this->s3Key,
			'status'             => $this->status->value,
			'attempts'           => $this->attempts,
			'last_error_code'    => $this->lastErrorCode,
			'last_error_message' => $this->lastErrorMessage,
			'lease_until_gmt'    => $this->leaseUntilGmt,
			'created_gmt'        => $this->createdGmt,
			'updated_gmt'        => $this->updatedGmt,
		];
	}
}

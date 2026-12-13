<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Sender;

use PV\MsOffsiteBackups\Queue\Operation;

/**
 * Immutable confirmation details passed to `pv/ms-offsite-backups/item_sent`
 * and `pv/ms-offsite-backups/item_sent/{module}` once S3 confirms an operation.
 */
final readonly class SendResult {

	public function __construct(
		public Operation $operation,
		public string $s3Key,
		public int $completedAt,
		public string $etag = '',
		public int $objectsDeleted = 0,
	) {
	}

	/**
	 * @return array{
	 *     operation: string,
	 *     s3_key: string,
	 *     completed_at: int,
	 *     etag: string,
	 *     objects_deleted: int,
	 * }
	 */
	public function toArray(): array {
		return [
			'operation'       => $this->operation->value,
			's3_key'          => $this->s3Key,
			'completed_at'    => $this->completedAt,
			'etag'            => $this->etag,
			'objects_deleted' => $this->objectsDeleted,
		];
	}
}

<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Queue;

/**
 * Snapshot of queue health: depth by status, oldest item age, operation totals,
 * per-module breakdown, and next scheduled cron time.
 */
final readonly class QueueStats {

	/**
	 * @param array<string, int>                                                 $byOperation
	 * @param array<string, array{queued: int, processing: int, failed: int}>    $byModule
	 */
	public function __construct(
		public int $queued,
		public int $processing,
		public int $staleLeases,
		public int $failed,
		public int $total,
		public ?string $oldestItemGmt,
		public ?int $oldestItemAgeSeconds,
		public array $byOperation,
		public array $byModule,
		public ?string $nextCronGmt,
	) {
	}

	/**
	 * @return array{
	 *     queued: int,
	 *     processing: int,
	 *     stale_leases: int,
	 *     failed: int,
	 *     total: int,
	 *     oldest_item_gmt: ?string,
	 *     oldest_item_age_seconds: ?int,
	 *     by_operation: array<string, int>,
	 *     by_module: array<string, array{queued: int, processing: int, failed: int}>,
	 *     next_cron_gmt: ?string,
	 * }
	 */
	public function toArray(): array {
		return [
			'queued'                  => $this->queued,
			'processing'              => $this->processing,
			'stale_leases'            => $this->staleLeases,
			'failed'                  => $this->failed,
			'total'                   => $this->total,
			'oldest_item_gmt'         => $this->oldestItemGmt,
			'oldest_item_age_seconds' => $this->oldestItemAgeSeconds,
			'by_operation'            => $this->byOperation,
			'by_module'               => $this->byModule,
			'next_cron_gmt'           => $this->nextCronGmt,
		];
	}
}

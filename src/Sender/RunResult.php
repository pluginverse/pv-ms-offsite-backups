<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Sender;

/**
 * Summary of one queue-processing run returned by `Sender::processQueue()`.
 */
final readonly class RunResult {

	public function __construct(
		public int $processed,
		public int $succeeded,
		public int $failed,
		public int $exhausted,
		public int $deletedObjects,
		public bool $stoppedByDeleteCap,
		public bool $stoppedByTimeBudget,
		public bool $stoppedByBatchLimit,
		public float $elapsedSeconds,
		public bool $stoppedByCircuitBreaker = false,
	) {
	}

	/**
	 * @return array{
	 *     processed: int,
	 *     succeeded: int,
	 *     failed: int,
	 *     exhausted: int,
	 *     deleted_objects: int,
	 *     stopped_by_delete_cap: bool,
	 *     stopped_by_time_budget: bool,
	 *     stopped_by_batch_limit: bool,
	 *     stopped_by_circuit_breaker: bool,
	 *     elapsed_seconds: float,
	 * }
	 */
	public function toArray(): array {
		return [
			'processed'                  => $this->processed,
			'succeeded'                  => $this->succeeded,
			'failed'                     => $this->failed,
			'exhausted'                  => $this->exhausted,
			'deleted_objects'            => $this->deletedObjects,
			'stopped_by_delete_cap'      => $this->stoppedByDeleteCap,
			'stopped_by_time_budget'     => $this->stoppedByTimeBudget,
			'stopped_by_batch_limit'     => $this->stoppedByBatchLimit,
			'stopped_by_circuit_breaker' => $this->stoppedByCircuitBreaker,
			'elapsed_seconds'            => round( $this->elapsedSeconds, 3 ),
		];
	}
}

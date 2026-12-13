<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups\Queue;

/**
 * Lifecycle states of a row in the network backup queue table.
 *
 * Confirmed items are deleted from the table after the owning module's action
 * fires, so only pending, in-flight, and exhausted items remain stored.
 */
enum QueueStatus: string {
	case Queued     = 'queued';
	case Processing = 'processing';
	case Failed     = 'failed';
}

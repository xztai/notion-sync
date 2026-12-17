<?php

namespace App\Services\Notion;

use RuntimeException;

/** Only local error codes may cross the boundary to logs, queues and the CLI. */
final class NotionException extends RuntimeException
{
    /** A permanent error requires a configuration or data change. */
    public function __construct(
        string $reason,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($reason);
    }
}

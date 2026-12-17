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
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($reason);
    }

    /** Tell the caller how long to defer a retry without holding the worker. */
    public static function throttled(int $seconds): self
    {
        return new self('rate_limited', retryable: true, retryAfter: max(1, $seconds));
    }
}

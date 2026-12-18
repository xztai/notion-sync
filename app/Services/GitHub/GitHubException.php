<?php

namespace App\Services\GitHub;

use RuntimeException;

final class GitHubException extends RuntimeException
{
    /** Only pass local codes to the worker, never the upstream response. */
    public function __construct(
        string $reason,
        public readonly bool $retryable = false,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($reason);
    }
}

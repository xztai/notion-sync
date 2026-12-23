<?php

namespace App\Services\Notion;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/** Requests sharing a Notion connection share its rate limit. */
final class NotionRateLimiter
{
    private const NEXT = 'notion:next-request-ms';

    // Add a millisecond to cover rounding of the wall clock in different processes.
    private const INTERVAL_MS = 351;

    /**
     * Hold the lock through the response so another process cannot miss Retry-After.
     *
     * @template T of array|Response
     *
     * @param  Closure(): T  $request
     * @return T
     */
    public function run(Closure $request, ?string $botId = null): array|Response
    {
        $suffix = $botId === null ? '' : ':'.$botId;
        $next = self::NEXT.$suffix;

        try {
            return Cache::lock('notion:request'.$suffix, 20)->block(15, function () use ($request, $next) {
                $wait = Cache::get($next, 0) - now()->getTimestampMs();

                if ($wait > self::INTERVAL_MS) {
                    throw NotionException::throttled((int) ceil($wait / 1000));
                }

                if ($wait > 0) {
                    Sleep::for($wait)->milliseconds();
                }

                $delay = self::INTERVAL_MS;

                try {
                    return $request();
                } catch (NotionException $error) {
                    $delay = max($delay, ($error->retryAfter ?? 0) * 1000);

                    throw $error;
                } finally {
                    Cache::put($next, now()->getTimestampMs() + $delay, (int) ceil($delay / 1000) + 2);
                }
            });
        } catch (LockTimeoutException) {
            throw new NotionException('request_busy', retryable: true);
        }
    }
}

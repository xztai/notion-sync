<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\GitHub\SyncGuide;
use Illuminate\Http\Request;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

final class GitHubWebhookController extends Controller
{
    /** Acknowledge a verified push without waiting for the Contents API. */
    public function __invoke(Request $request): Response
    {
        $body = $request->getContent();
        $secret = config('github.webhook_secret');
        if (! $request->isSecure() || ! is_string($secret) || blank($secret)
            || ! hash_equals('sha256='.hash_hmac('sha256', $body, $secret), (string) $request->header('X-Hub-Signature-256'))) {
            return response()->json(['message' => 'Доступ запрещён.'], 403);
        }

        $event = $request->header('X-GitHub-Event');
        if ($event === 'ping') {
            return response()->json(['status' => 'ok']);
        }

        if ($event !== 'push') {
            return response()->noContent();
        }

        $delivery = $request->header('X-GitHub-Delivery');
        $push = json_decode($body, true);
        $repo = $push['repository']['full_name'] ?? null;
        $ref = $push['ref'] ?? null;
        if (! Str::isUuid($delivery) || ! is_string($repo) || blank($repo) || ! is_string($ref) || blank($ref)) {
            return response()->json(['message' => 'Некорректные данные push.'], 422);
        }

        if ($repo !== config('github.repo') || $ref !== 'refs/heads/'.config('github.branch')) {
            return response()->noContent();
        }

        try {
            $queued = $this->enqueue($delivery);
        } catch (PDOException) {
            return response()->json(['message' => 'Очередь временно недоступна.'], 503);
        }

        return $queued
            ? response()->json(['status' => 'queued'], 202)
            : response()->json(['status' => 'duplicate']);
    }

    private function enqueue(string $delivery): bool
    {
        /** @var DatabaseQueue $queue */
        $queue = Queue::connection('database');
        $db = $queue->getDatabase();

        return $db->transaction(function () use ($delivery, $db, $queue) {
            $new = $db->table('webhook_deliveries')->insertOrIgnore([
                'provider' => 'github',
                'delivery_id' => $delivery,
                'event_type' => 'push',
                'received_at' => now('UTC'),
            ]);

            if (! $new) {
                return false;
            }

            // Both inserts must roll back if the queue cannot accept this delivery.
            $queue->push((new SyncGuide)->beforeCommit());

            return true;
        });
    }
}

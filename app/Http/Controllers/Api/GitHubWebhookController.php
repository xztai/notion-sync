<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\GitHub\SyncGuide;
use App\Models\GitHubConnection;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

final class GitHubWebhookController extends Controller
{
    /** Acknowledge a verified push without waiting for the GitHub API. */
    public function __invoke(Request $request, string $webhookId): Response
    {
        $signature = (string) $request->header('X-Hub-Signature-256');
        if (! $request->isSecure() || ! preg_match('/\Asha256=[0-9a-f]{64}\z/', $signature)) {
            return $this->forbidden();
        }

        /** @var DatabaseQueue $queue */
        $queue = Queue::connection('database');
        $db = $queue->getDatabase();

        try {
            // Keep the verified settings current until the delivery and job are recorded.
            return $db->transaction(function () use ($request, $webhookId, $signature, $queue, $db) {
                $connection = GitHubConnection::on($db->getName())->where('webhook_id', $webhookId)
                    ->lockForUpdate()->first();
                $secret = $connection?->webhook_secret;
                if (! is_string($secret) || $secret === ''
                    || ! hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
                    return $this->forbidden();
                }

                return $this->receive($request, $connection, $queue);
            });
        } catch (DecryptException) {
            return $this->forbidden();
        } catch (PDOException) {
            return response()->json(['message' => 'Очередь временно недоступна.'], 503);
        }
    }

    private function receive(Request $request, GitHubConnection $connection, DatabaseQueue $queue): Response
    {
        $event = $request->header('X-GitHub-Event');
        if (! in_array($event, ['ping', 'push'], true)) {
            return response()->noContent();
        }

        $payload = json_decode($request->getContent(), true);
        $repo = $payload['repository']['full_name'] ?? null;
        if (! is_string($repo) || blank($repo)) {
            return response()->json(['message' => 'Некорректные данные события.'], 422);
        }

        if ($event === 'ping') {
            if (strtolower($repo) !== $connection->repository) {
                return response()->noContent();
            }

            $connection->last_ping_at = now('UTC');
            $connection->save();

            return response()->json(['status' => 'ok']);
        }

        $delivery = $request->header('X-GitHub-Delivery');
        $ref = $payload['ref'] ?? null;
        if (! Str::isUuid($delivery) || ! is_string($ref) || blank($ref)) {
            return response()->json(['message' => 'Некорректные данные push.'], 422);
        }

        if (strtolower($repo) !== $connection->repository || $ref !== 'refs/heads/'.$connection->branch) {
            return response()->noContent();
        }

        $new = $queue->getDatabase()->table('github_webhook_deliveries')->insertOrIgnore([
            'github_connection_id' => $connection->id,
            'delivery_id' => $delivery,
            'received_at' => now('UTC'),
        ]);
        if (! $new) {
            return response()->json(['status' => 'duplicate']);
        }

        // Both inserts must roll back if the queue cannot accept this delivery.
        $queue->push((new SyncGuide($connection->id, $connection->generation))->beforeCommit());

        return response()->json(['status' => 'queued'], 202);
    }

    private function forbidden(): Response
    {
        return response()->json(['message' => 'Доступ запрещён.'], 403);
    }
}

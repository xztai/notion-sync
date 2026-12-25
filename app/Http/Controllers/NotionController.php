<?php

namespace App\Http\Controllers;

use App\Jobs\Notion\SyncNotion;
use App\Models\NotionConnection;
use App\Models\SyncRun;
use App\Services\Notion\NotionClient;
use App\Services\Notion\NotionException;
use App\Services\Notion\NotionOAuth;
use App\Services\Notion\NotionSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class NotionController extends Controller
{
    private const STATE = 'notion.oauth_state';

    /** Show the active source, private import status, and sources shared with this connection. */
    public function index(Request $request, NotionClient $client): View
    {
        abort_unless(NotionSettings::usesOAuth(), 404);
        $connection = NotionSettings::connection($request);
        $forGitHub = $request->query('for') === 'github';
        $sources = [];
        $notice = null;
        $latestRun = null;

        if (! $forGitHub && $connection !== null && ! $connection->needs_reauthorization) {
            $latestRun = $connection->active_source_id === null ? null : SyncRun::query()
                ->where('notion_source_id', $connection->active_source_id)->latest('started_at')->latest('id')->first();

            try {
                $sources = iterator_to_array($client->forConnection($connection)->dataSources(), false);
            } catch (NotionException $error) {
                $notice = $this->message($error);
            }

            $connection->refresh()->load('activeSource');
        }

        return view('notion.index', compact('connection', 'sources', 'notice', 'latestRun', 'forGitHub') + [
            'configured' => NotionSettings::oauthConfigured(),
        ]);
    }

    /** Start a short-lived authorization tied to this browser session. */
    public function authorize(Request $request, NotionOAuth $oauth): RedirectResponse
    {
        abort_unless(NotionSettings::oauthConfigured(), 404);
        $state = Str::random(48);
        $request->session()->put(self::STATE, [
            'value' => $state,
            'expires_at' => now()->addMinutes(10)->timestamp,
            'for_github' => $request->query('for') === 'github',
        ]);

        return redirect()->away($oauth->authorizationUrl($state));
    }

    /** Consume state once and establish a newly generated authenticated session. */
    public function callback(Request $request, NotionOAuth $oauth, NotionClient $client): RedirectResponse
    {
        abort_unless(NotionSettings::oauthConfigured(), 404);
        $expected = $request->session()->pull(self::STATE);
        $state = $request->query('state');
        $code = $request->query('code');
        $forGitHub = $expected['for_github'] ?? false;
        $retry = redirect()->route('notion.index', $forGitHub ? ['for' => 'github'] : []);

        if ($expected === null || ! is_string($state) || ! hash_equals($expected['value'], $state)
            || $expected['expires_at'] <= now()->timestamp) {
            return $retry->with('notion.notice', 'Срок входа истёк. Начните вход в Notion заново.');
        }

        if ($request->query->has('error') || ! is_string($code) || blank($code)) {
            return $retry->with('notion.notice', 'Разрешение на подключение Notion не получено.');
        }

        try {
            ['connection' => $connection, 'previousSource' => $previousSource] = $oauth->authorize($code);
        } catch (NotionException $error) {
            return $retry->with('notion.notice', $this->message($error));
        }

        $request->session()->regenerate(true);
        $request->session()->put(NotionSettings::SESSION_CONNECTION, $connection->id);

        if ($previousSource !== null) {
            try {
                $connection = $this->activate($connection, $client->forConnection($connection)->dataSource($previousSource));
                SyncNotion::dispatchFor($connection, full: true);
            } catch (NotionException $error) {
                return $retry->with('notion.notice', $this->message($error));
            }
        }

        return redirect()->route($forGitHub ? 'github.index' : 'notion.index');
    }

    /** Validate the posted ID against Notion with the current account's grant. */
    public function select(Request $request, NotionClient $client): RedirectResponse
    {
        $connection = $this->connection($request);
        $id = $request->validate(['data_source_id' => ['required', 'uuid']])['data_source_id'];

        try {
            $connection = $this->activate($connection, $client->forConnection($connection)->dataSource($id));
            SyncNotion::dispatchFor($connection, full: true);
        } catch (NotionException $error) {
            return $this->redirectWith($this->message($error));
        }

        return $this->redirectWith('Запрошена загрузка выбранного источника.');
    }

    /** Request a full refresh for the active selection. */
    public function sync(Request $request): RedirectResponse
    {
        $connection = $this->connection($request);
        if ($connection->active_source_id === null || $connection->needs_reauthorization) {
            return $this->redirectWith('Подключите Notion и выберите источник данных.');
        }

        SyncNotion::dispatchFor($connection, full: true);

        return $this->redirectWith('Запрошена загрузка выбранного источника.');
    }

    /** End the browser session while allowing the saved connection to keep syncing. */
    public function logout(Request $request): RedirectResponse
    {
        abort_unless(NotionSettings::usesOAuth(), 404);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('articles.index');
    }

    private function connection(Request $request): NotionConnection
    {
        abort_unless(NotionSettings::oauthConfigured(), 404);
        $connection = NotionSettings::connection($request);
        abort_if($connection === null, 403);

        return $connection;
    }

    private function activate(NotionConnection $selection, array $metadata): NotionConnection
    {
        return DB::transaction(function () use ($selection, $metadata) {
            $connection = NotionConnection::lockForUpdate()->findOrFail($selection->id);
            if ($connection->selection_version !== $selection->selection_version || $connection->needs_reauthorization) {
                throw new NotionException('oauth_stale_selection');
            }

            $source = $connection->sources()->updateOrCreate(['data_source_id' => $metadata['id']], ['name' => $metadata['name']]);
            if ($connection->active_source_id !== $source->id) {
                $connection->update(['active_source_id' => $source->id, 'selection_version' => $connection->selection_version + 1]);
            }

            return $connection;
        });
    }

    private function redirectWith(string $notice): RedirectResponse
    {
        return redirect()->route('notion.index')->with('notion.notice', $notice);
    }

    private function message(NotionException $error): string
    {
        return match ($error->getMessage()) {
            'access_denied', 'http_404', 'invalid_data_source' => 'Источник недоступен. Проверьте доступ и флажок Published в Notion.',
            'oauth_reauthorize' => 'Разрешение Notion истекло. Подключите Notion снова.',
            'oauth_stale_selection' => 'Подключение изменилось. Обновите страницу и повторите действие.',
            default => 'Не удалось связаться с Notion. Повторите попытку.',
        };
    }
}

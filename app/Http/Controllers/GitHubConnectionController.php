<?php

namespace App\Http\Controllers;

use App\Models\NotionConnection;
use App\Models\SyncRun;
use App\Services\Notion\NotionSettings;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class GitHubConnectionController extends Controller
{
    /** Show connection settings and current import state only in the owner's session. */
    public function index(Request $request): View|RedirectResponse
    {
        $owner = NotionSettings::connection($request);
        if ($owner === null || $owner->needs_reauthorization) {
            return redirect()->route('notion.index', ['for' => 'github']);
        }

        $connection = $owner->githubConnection()->first();
        $webhookUrl = $connection !== null && Route::has('github.webhook')
            ? rtrim(config('app.url'), '/').route('github.webhook', ['webhookId' => $connection->webhook_id], absolute: false)
            : null;
        $latestRun = $connection === null ? null : SyncRun::query()
            ->where('github_connection_id', $connection->id)
            ->where('github_generation', $connection->generation)
            ->latest('started_at')->latest('id')->first();

        return view('github.index', compact('connection', 'webhookUrl', 'latestRun'));
    }

    /** Save one repository per account and invalidate obsolete webhook deliveries. */
    public function save(Request $request): RedirectResponse
    {
        $owner = NotionSettings::connection($request);
        abort_if($owner === null || $owner->needs_reauthorization, 403);

        $input = $request->validate([
            'repository' => ['required', 'string', 'max:140', 'regex:~\A[a-z0-9][a-z0-9-]{0,38}/(?!\.\.?\z)[a-z0-9_.-]{1,100}\z~i'],
            'branch' => ['bail', 'nullable', 'string', 'max:255', function (string $attribute, string $value, Closure $fail): void {
                if (! $this->validBranch($value)) {
                    $fail('Укажите допустимое имя ветки.');
                }
            }],
            'access_token' => ['nullable', 'string', 'max:1024', 'regex:/\A[\x21-\x7e]+\z/'],
            'clear_access_token' => ['sometimes', 'boolean'],
        ], [
            'repository.required' => 'Укажите репозиторий в формате owner/repo.',
            'repository.regex' => 'Укажите репозиторий в формате owner/repo.',
            'access_token.regex' => 'Токен должен быть указан без пробелов.',
        ]);
        $repository = strtolower($input['repository']);
        $branch = $input['branch'] ?? 'main';

        DB::transaction(function () use ($owner, $input, $repository, $branch): void {
            $currentOwner = NotionConnection::lockForUpdate()->find($owner->id);
            abort_if($currentOwner === null || $currentOwner->needs_reauthorization, 403);
            $connection = $currentOwner->githubConnection()->lockForUpdate()->firstOrNew();
            $repositoryChanged = $connection->repository !== $repository;
            if ($repositoryChanged || $connection->branch !== $branch) {
                $connection->fill([
                    'repository' => $repository,
                    'branch' => $branch,
                    'generation' => $connection->exists ? $connection->generation + 1 : 1,
                    'webhook_id' => Str::uuid()->toString(),
                    'webhook_secret' => Str::random(48),
                    'last_ping_at' => null,
                ]);
            }

            if (isset($input['access_token'])) {
                $connection->access_token = $input['access_token'];
            } elseif ($repositoryChanged || ($input['clear_access_token'] ?? false)) {
                $connection->access_token = null;
            }

            $connection->save();
        });

        return redirect()->route('github.index')->with('github.notice', 'Настройки GitHub сохранены.');
    }

    private function validBranch(string $branch): bool
    {
        if ($branch === '@' || str_starts_with($branch, '-') || str_ends_with($branch, '.')
            || str_contains($branch, '..') || str_contains($branch, '@{')
            || strpbrk($branch, ' ~^:?*[\\') !== false || preg_match('/[[:cntrl:]]/', $branch)) {
            return false;
        }

        foreach (explode('/', $branch) as $component) {
            if ($component === '' || str_starts_with($component, '.') || str_ends_with($component, '.lock')) {
                return false;
            }
        }

        return true;
    }
}

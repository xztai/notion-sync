<?php

namespace App\Http\Middleware;

use App\Services\Notion\NotionSettings;
use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;

final class StartPortalSession extends StartSession
{
    public function __construct(SessionManager $manager, CacheFactory $cache)
    {
        parent::__construct($manager, fn () => $cache);
    }

    /** Serialize OAuth session access so a concurrent read cannot undo logout. */
    public function handle($request, Closure $next)
    {
        if (NotionSettings::usesOAuth()) {
            $request->route()->block(60, 30);
        } elseif ($request->routeIs('api.articles.*')) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }

    /** Avoid persisting the provider's code or state as the previous URL. */
    protected function storeCurrentUrl($request, $session)
    {
        if (! $request->routeIs('notion.callback', 'notion.authorize')) {
            parent::storeCurrentUrl($request, $session);
        }
    }
}

<?php

namespace App\Http\Middleware;

use App\Services\Notion\NotionSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PreventNotionCaching
{
    /** A browser session can see a different representation of the same URL. */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (NotionSettings::usesOAuth()) {
            $response->headers->set('Cache-Control', 'private, no-store');

            if ($request->routeIs('notion.*', 'github.*')) {
                $response->headers->set('Referrer-Policy', 'no-referrer');
            }
        }

        return $response;
    }
}

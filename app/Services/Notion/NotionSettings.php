<?php

namespace App\Services\Notion;

use App\Models\NotionConnection;
use Illuminate\Http\Request;

final class NotionSettings
{
    public const SESSION_CONNECTION = 'notion.connection_id';

    /** Treat partial OAuth configuration as OAuth mode so PAT snapshots stay private. */
    public static function usesOAuth(): bool
    {
        return filled(config('services.notion.client_id')) || filled(config('services.notion.client_secret'))
            || filled(config('services.notion.redirect_uri'));
    }

    /** Determine whether the provider can complete an authorization. */
    public static function oauthConfigured(): bool
    {
        return filled(config('services.notion.client_id')) && filled(config('services.notion.client_secret'));
    }

    /** Keep the callback URI identical for the authorization and token exchange. */
    public static function redirectUri(): string
    {
        return config('services.notion.redirect_uri')
            ?: rtrim(config('app.url'), '/').'/auth/notion/callback';
    }

    /** Resolve the account through the server-side session established by the OAuth callback. */
    public static function connection(Request $request): ?NotionConnection
    {
        return NotionConnection::find(self::sessionConnectionId($request));
    }

    /** Return the authenticated session identity when OAuth is fully configured. */
    public static function sessionConnectionId(Request $request): ?int
    {
        if (! self::oauthConfigured() || ! $request->hasSession()) {
            return null;
        }

        $id = $request->session()->get(self::SESSION_CONNECTION);

        return is_int($id) ? $id : null;
    }
}

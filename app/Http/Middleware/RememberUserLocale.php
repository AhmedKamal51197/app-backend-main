<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Remember the app language of a signed-in user (Accept-Language / app-language)
 * so push and email notifications are sent in that language.
 * Runs after the response; never resolves a token by itself.
 */
class RememberUserLocale
{
    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }

    public function terminate(Request $request, $response): void
    {
        try {
            $guard = Auth::guard('api');
            if (!$guard->hasUser()) {
                return;
            }

            $header = (string) ($request->header('app-language') ?: $request->header('Accept-Language', ''));
            $locale = strtolower(substr(trim($header), 0, 2));
            if (!in_array($locale, ['ar', 'en'], true)) {
                return;
            }

            $user = $guard->user();
            if ($user && $user->getAttribute('locale') !== $locale) {
                $user->forceFill(['locale' => $locale])->saveQuietly();
            }
        } catch (Throwable $exception) {
            // best effort only
        }
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * The app chooses the page size with `limit`: keep it within reason so one
 * request can never load a whole table. The dashboard is not limited.
 */
class CapPageLimit
{
    public const MAX = 100;

    public function handle(Request $request, Closure $next): mixed
    {
        $limit = $request->query('limit');

        if ($limit !== null && $request->is('api/*')) {
            $request->query->set('limit', (string) (is_numeric($limit) && $limit >= 1 ? min((int) $limit, self::MAX) : 15));
        }

        return $next($request);
    }
}

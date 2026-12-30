<?php

namespace App\Http\Middleware;

use App\Traits\ApiResponse;
use Closure;
use Illuminate\Http\Request;

/**
 * A banned account can't start anything new (project, service, work, proposal, purchase).
 */
class NotBannedMiddleware
{
    use ApiResponse;

    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();

        if ($user?->isBanned()) {
            return $this->jsonErrorWithData(
                $user->ban_expires_at
                    ? __('Your account is banned until :date', ['date' => $user->ban_expires_at->format('Y-m-d')])
                    : __('Your account is permanently banned'),
                ['ban' => $user->banInfo()],
                403
            );
        }

        return $next($request);
    }
}

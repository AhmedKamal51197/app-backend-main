<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A device (FCM registration token) that receives push notifications for a user.
 */
class UserDevice extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'last_used_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Attach a token to a user. A token belongs to one user only: when a device
     * signs in with another account it moves to that account.
     */
    public static function register(User $user, string $token, ?string $platform = null): void
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 255) {
            return;
        }

        // the previous account on this phone must stop receiving its notifications here
        User::query()->where('fcm_token', $token)->where('id', '!=', $user->getAttribute('id'))->update(['fcm_token' => null]);

        static::query()->updateOrCreate(
            ['token' => $token],
            array_filter([
                'user_id' => $user->getAttribute('id'),
                'platform' => $platform,
                'last_used_at' => now(),
            ], fn ($value) => $value !== null)
        );
    }
}

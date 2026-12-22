<?php

namespace App\Modules\Access\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One sign-in, sign-out or refused sign-in, with where it came from.
 */
class LoginEvent extends Model
{
    public const LOGIN = 'login';

    public const LOGOUT = 'logout';

    /** Wrong email or password. */
    public const FAILED = 'failed';

    /** Right password, but the account is deactivated. */
    public const BLOCKED = 'blocked';

    /** Too many tries, so not even checked. */
    public const LOCKED = 'locked';

    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id', 'email', 'event', 'ip_address', 'user_agent', 'browser', 'platform', 'device_type',
        'country', 'city', 'latitude', 'longitude', 'location_source',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

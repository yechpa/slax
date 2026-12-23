<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Claude agent member: the user row carries the name and avatar, this one the agent's rules.
 * `general` answers anyone; `claudette` answers her owner only.
 *
 * @property int $user_id
 * @property string $slug
 * @property bool $enabled
 * @property int|null $owner_user_id
 * @property int $context_messages
 */
class Agent extends Model
{
    public const GENERAL = 'general';

    public const CLAUDETTE = 'claudette';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    public static function bySlug(string $slug): ?self
    {
        return self::where('slug', $slug)->first();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * User ids of the agents `$user` may not talk to or add anywhere (Claudette, unless
     * they are her owner): left out of the directory, refused in conversations.
     *
     * @return list<int>
     */
    public static function userIdsHiddenFrom(User $user): array
    {
        return self::where('slug', self::CLAUDETTE)
            ->get()
            ->reject(fn (self $agent) => $agent->mayBeUsedBy($user))
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public function mayBeUsedBy(User $user): bool
    {
        if ($user->isAgent() || $user->isBanned()) {
            return false;
        }

        return $this->slug === self::CLAUDETTE
            ? $this->owner_user_id !== null && $this->owner_user_id === $user->id
            : true;
    }
}

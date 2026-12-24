<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message that addressed an agent, waiting for (or past) its answer. `refused` ones were
 * never queued: the agent is off (`error = off`) or the requester is over the daily limit
 * (`error = limit`).
 *
 * @property int $id
 * @property int $agent_user_id
 * @property int $message_id
 * @property int $channel_id
 * @property int|null $thread_root_id
 * @property int $requester_id
 * @property string $status
 * @property int $attempts
 * @property string|null $error
 */
class AgentRequest extends Model
{
    public const PENDING = 'pending';

    public const CLAIMED = 'claimed';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const REFUSED = 'refused';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['claimed_at' => 'datetime'];
    }

    /** @return BelongsTo<Channel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }
}

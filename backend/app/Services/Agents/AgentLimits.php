<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\AgentRequest;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * General Claude's daily budget: per person and in all, the day running from midnight in
 * Asia/Jerusalem. Refused requests cost nothing and do not count. The owner (Claudette's) is
 * counted toward the total but never refused.
 */
class AgentLimits
{
    public const TIMEZONE = 'Asia/Jerusalem';

    public function allows(Agent $agent, User $requester): bool
    {
        if ($this->isOwner($requester)) {
            return true;
        }

        $today = AgentRequest::where('agent_user_id', $agent->user_id)
            ->where('status', '!=', AgentRequest::REFUSED)
            ->where('created_at', '>=', $this->startOfToday());

        return (clone $today)->where('requester_id', $requester->id)->count() < (int) config('slax.agents.general_daily_per_person')
            && $today->count() < (int) config('slax.agents.general_daily_total');
    }

    /** Midnight in Jerusalem, as a UTC instant (the timestamps are stored in UTC). */
    public function startOfToday(): Carbon
    {
        return Carbon::now(self::TIMEZONE)->startOfDay()->utc();
    }

    private function isOwner(User $user): bool
    {
        $ownerId = Agent::bySlug(Agent::CLAUDETTE)?->owner_user_id;

        return $ownerId !== null && $ownerId === $user->id;
    }
}

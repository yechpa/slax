<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\AgentRequest;
use App\Models\Channel;
use App\Models\Message;
use App\Services\AuditLogger;
use App\Services\Push\Mentions;
use Throwable;

/**
 * Decides which agents a new message addresses and queues (or refuses) a request for each.
 * Never for a message written by an agent, so agents cannot set each other off.
 *
 * A one-to-one DM with an agent addresses it with every message; elsewhere an "@name" mention
 * does, in a public channel (the agent joins) or where the agent is already a member. An agent
 * the author may not use stays silent: no row, no note, no trace.
 */
class AgentRouter
{
    public function __construct(
        private readonly AgentLimits $limits,
        private readonly AgentNotes $notes,
        private readonly AuditLogger $audit,
    ) {}

    public function route(Message $message): void
    {
        $author = $message->user;
        if ($author->isAgent()) {
            return;
        }
        $channel = $message->channel;

        // Each agent on its own: one failing (a note that cannot be posted) must not drop the others.
        foreach (Agent::with('user')->orderBy('user_id')->get() as $agent) {
            try {
                if ($agent->mayBeUsedBy($author) && $this->addresses($message, $channel, $agent)) {
                    $this->queue($message, $channel, $agent);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function addresses(Message $message, Channel $channel, Agent $agent): bool
    {
        $isMember = $channel->hasMember($agent->user);
        if ($channel->kind === Channel::KIND_DM) {
            return $isMember;
        }
        if (! $channel->isPublic() && ! $isMember) {
            return false;
        }

        return Mentions::mentioned($message->body, [$agent->user_id => $agent->user->name]) !== [];
    }

    private function queue(Message $message, Channel $channel, Agent $agent): void
    {
        if ($channel->isPublic()) {
            $channel->addMember($agent->user);
        }

        $threadRootId = $message->parent_id ?? ($channel->kind === Channel::KIND_DM ? null : $message->id);
        $attributes = [
            'agent_user_id' => $agent->user_id,
            'message_id' => $message->id,
            'channel_id' => $channel->id,
            'thread_root_id' => $threadRootId,
            'requester_id' => $message->user_id,
        ];

        // A banned agent is as good as off.
        if (! $agent->enabled || $agent->user->isBanned()) {
            // The first refusal of the day in this thread explains; the next ones stay quiet.
            $noteDue = ! AgentRequest::where('agent_user_id', $agent->user_id)
                ->where('channel_id', $channel->id)
                ->where('thread_root_id', $threadRootId)
                ->where('status', AgentRequest::REFUSED)
                ->where('error', 'off')
                ->where('created_at', '>=', $this->limits->startOfToday())
                ->exists();
            $this->refuse($agent, $attributes, 'off', $noteDue);

            return;
        }
        if (! $this->limits->allows($agent, $message->user)) {
            // One explanation per person and day: the next refusals are stored quietly.
            $noteDue = ! AgentRequest::where('agent_user_id', $agent->user_id)
                ->where('requester_id', $message->user_id)
                ->where('status', AgentRequest::REFUSED)
                ->where('error', 'limit')
                ->where('created_at', '>=', $this->limits->startOfToday())
                ->exists();
            $this->refuse($agent, $attributes, 'limit', $noteDue);

            return;
        }

        AgentRequest::firstOrCreate(
            ['agent_user_id' => $agent->user_id, 'message_id' => $message->id],
            $attributes + ['status' => AgentRequest::PENDING],
        );
    }

    /** @param  array<string, mixed>  $attributes */
    private function refuse(Agent $agent, array $attributes, string $reason, bool $withNote): void
    {
        $request = AgentRequest::firstOrCreate(
            ['agent_user_id' => $attributes['agent_user_id'], 'message_id' => $attributes['message_id']],
            $attributes + ['status' => AgentRequest::REFUSED, 'error' => $reason],
        );
        if (! $request->wasRecentlyCreated) {
            return;
        }
        $this->audit->recordAgentRequest($request);
        if ($withNote) {
            $this->notes->post($agent, $request, $reason);
        }
    }
}

<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\AgentRequest;
use App\Services\MessagePoster;
use Ramsey\Uuid\Uuid;

/**
 * A short notice posted as the agent (limit reached, agent off, could not answer), in the
 * request's thread, or in the conversation for a one-to-one DM, in the requester's language.
 */
class AgentNotes
{
    public function __construct(private readonly MessagePoster $poster) {}

    /** At most once per (key, request): the client id is derived from both. */
    public function post(Agent $agent, AgentRequest $request, string $key): void
    {
        $agentUser = $agent->user;
        $body = __("agents.$key", ['agent' => $agentUser->name], $request->requester->locale);
        $clientId = Uuid::uuid5(Uuid::NAMESPACE_URL, "slax-agent-note:$key:{$request->id}")->toString();

        $this->poster->post($agentUser, $request->channel, $body, $request->thread_root_id, $clientId);
    }
}

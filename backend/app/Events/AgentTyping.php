<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An agent started (or stopped) working on a request, shown as "typing" to the members of
 * the channel. Sent at once, not queued: a typing hint that arrives after the answer is noise.
 * Unlike message events it describes no stored state, so there is no transaction to wait for.
 */
class AgentTyping implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public readonly int $channelId,
        public readonly int $agentUserId,
        public readonly ?int $parentId,
        public readonly bool $typing,
    ) {}

    public function broadcastAs(): string
    {
        return 'agent.typing';
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("channel.{$this->channelId}")];
    }

    /** @return array{user_id: int, parent_id: int|null, typing: bool} */
    public function broadcastWith(): array
    {
        return ['user_id' => $this->agentUserId, 'parent_id' => $this->parentId, 'typing' => $this->typing];
    }
}

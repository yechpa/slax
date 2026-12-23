<?php

namespace App\Listeners;

use App\Events\MessageCreated;
use App\Models\Message;
use App\Services\Agents\AgentRouter;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Throwable;

/**
 * Queues the agent requests of a new message, once it is committed. Edits never come here (only
 * MessageCreated does). Whatever goes wrong is reported and swallowed: the message is sent and
 * its author gets their 201.
 */
class QueueAgentRequests implements ShouldHandleEventsAfterCommit
{
    public function __construct(private readonly AgentRouter $router) {}

    public function handle(MessageCreated $event): void
    {
        try {
            $message = Message::with(['channel', 'user'])->find($event->messageId);
            if ($message !== null) {
                $this->router->route($message);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}

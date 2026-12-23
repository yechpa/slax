<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\AgentRequest;
use App\Models\File;
use App\Models\Message;
use Illuminate\Database\Eloquent\Builder;

/** What the agent is shown of the conversation: oldest first, deleted messages left out, long bodies cut. */
class AgentContext
{
    public const MAX_BODY = 2000;

    /** @return list<array{author: string, is_agent: bool, at: string, body: string, files: list<string>}> */
    public static function for(AgentRequest $request): array
    {
        $message = Message::findOrFail($request->message_id);

        if ($message->parent_id !== null) {
            // In a thread: the root, then the last replies up to and including this message.
            $limit = Agent::findOrFail($request->agent_user_id)->context_messages;
            $replies = self::display()
                ->where('parent_id', $message->parent_id)
                ->where('id', '<=', $message->id)
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->reverse();
            $root = self::display()->whereKey($message->parent_id)->get();
            $messages = $root->concat($replies);
        } else {
            $limit = Agent::findOrFail($request->agent_user_id)->context_messages;
            $messages = self::display()
                ->where('channel_id', $request->channel_id)
                ->whereNull('parent_id')
                ->where('id', '<=', $message->id)
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->reverse();
        }

        return $messages->map(fn (Message $m) => self::entry($m))->values()->all();
    }

    /** @return array{author: string, is_agent: bool, at: string, body: string, files: list<string>} */
    public static function entry(Message $message): array
    {
        return [
            'author' => $message->user->name,
            'is_agent' => $message->user->isAgent(),
            'at' => $message->created_at->toISOString(),
            'body' => self::cut($message->body),
            'files' => $message->files->map(fn (File $file) => $file->display_name)->values()->all(),
        ];
    }

    private static function cut(string $body): string
    {
        return mb_strlen($body) > self::MAX_BODY ? mb_substr($body, 0, self::MAX_BODY).'…' : $body;
    }

    /** @return Builder<Message> */
    private static function display()
    {
        // Deleted messages are skipped before the window is cut, so it stays full of live ones.
        return Message::query()->forDisplay()->whereNull('deleted_at');
    }
}

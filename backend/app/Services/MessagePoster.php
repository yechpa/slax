<?php

namespace App\Services;

use App\Events\MessageCreated;
use App\Models\Channel;
use App\Models\File;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The one way a new message is written, for people (MessageController) and agents alike:
 * parent and file checks, the channel lock, the membership re-check as the given author
 * (not the request user), the idempotent insert, file attachment and the MessageCreated event.
 */
class MessagePoster
{
    /**
     * @param  list<int>  $fileIds
     * @return Message|null null when this author already sent a message under $clientId (a replay)
     */
    public function post(User $author, Channel $channel, string $body, ?int $parentId, string $clientId, array $fileIds = []): ?Message
    {
        // One level of threads: the parent is a top-level message of this channel (deleted or not).
        if ($parentId !== null && ! Message::whereKey($parentId)->where('channel_id', $channel->id)->whereNull('parent_id')->exists()) {
            throw ValidationException::withMessages(['parent_id' => 'The parent must be a top-level message of this channel.']);
        }
        // Checked again, atomically, when attaching (a concurrent message may take a file meanwhile).
        if ($fileIds !== [] && File::attachableBy($author, $channel)->whereKey($fileIds)->count() !== count($fileIds)) {
            throw $this->unattachableFiles();
        }

        return DB::transaction(function () use ($author, $channel, $body, $parentId, $clientId, $fileIds): ?Message {
            // Posts to one channel commit one at a time, so ids become visible in increasing
            // order and an `after` cursor cannot skip a message that committed late.
            Channel::whereKey($channel->id)->lockForUpdate()->first();
            // Membership again, under the lock: a removal committed since the caller's check wins.
            Gate::forUser($author)->authorize('post', $channel);

            // A concurrent request with the same client_id may have inserted it since the caller's
            // replay check: no row then (and no aborted transaction), and the caller answers the replay.
            $id = DB::scalar(
                'INSERT INTO messages (channel_id, user_id, parent_id, body, client_id, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (user_id, client_id) DO NOTHING
                 RETURNING id',
                [$channel->id, $author->id, $parentId, $body, $clientId, $now = now(), $now],
                useReadPdo: false,
            );
            if ($id === null) {
                return null;
            }

            // Before the event below renders its payload. A file attached elsewhere since the
            // check above fails the whole post (and rolls the message back).
            if ($fileIds !== [] && File::attachableBy($author, $channel)->whereKey($fileIds)->update(['message_id' => $id]) !== count($fileIds)) {
                throw $this->unattachableFiles();
            }

            $message = Message::findOrFail($id);
            MessageCreated::dispatch($message);

            return $message;
        });
    }

    private function unattachableFiles(): ValidationException
    {
        return ValidationException::withMessages([
            'file_ids' => 'Each file must be your own upload to this channel from the last 24 hours, not attached to another message.',
        ]);
    }
}

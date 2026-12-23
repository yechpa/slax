<?php

namespace App\Http\Controllers;

use App\Events\AgentTyping;
use App\Http\Resources\MessageResource;
use App\Models\Agent;
use App\Models\AgentRequest;
use App\Models\Channel;
use App\Models\Message;
use App\Models\User;
use App\Services\Agents\AgentContext;
use App\Services\Agents\AgentNotes;
use App\Services\AuditLogger;
use App\Services\MessagePoster;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Throwable;

/** What an agent's worker calls (token of the agent): take the next request, answer it, or give up on it. */
class AgentRequestController extends Controller
{
    /** A claim not answered within this many minutes is taken back. */
    public const STALE_MINUTES = 6;

    public const MAX_ATTEMPTS = 2;

    /** A request nobody picked up within this many minutes is given up on. */
    public const EXPIRE_MINUTES = 60;

    public function __construct(
        private readonly AgentNotes $notes,
        private readonly MessagePoster $poster,
        private readonly AuditLogger $audit,
    ) {}

    public function claim(Request $request): JsonResponse|Response
    {
        $agent = Agent::with('user')->findOrFail($request->user()->id);
        $this->releaseStale($agent);
        $this->expirePending($agent);

        $claimed = null;
        while ($claimed === null) {
            $claimed = DB::transaction(function () use ($agent): ?AgentRequest {
                // skipLocked: a second worker claiming at the same time gets the next one, not this one.
                $next = AgentRequest::where('agent_user_id', $agent->user_id)
                    ->where('status', AgentRequest::PENDING)
                    ->orderBy('id')
                    ->lock('for update skip locked')
                    ->first();
                if ($next === null) {
                    return null;
                }
                $gone = $this->isGone($next);
                $next->update($gone
                    ? ['status' => AgentRequest::FAILED, 'error' => 'gone']
                    : ['status' => AgentRequest::CLAIMED, 'attempts' => $next->attempts + 1, 'claimed_at' => now()]);

                return $gone ? $next->setAttribute('status', AgentRequest::FAILED) : $next;
            });
            if ($claimed === null) {
                return response()->noContent();
            }
            if ($claimed->status === AgentRequest::FAILED) {
                // The question was deleted before anyone looked at it: nothing to answer. Try the next.
                $this->audit->recordAgentRequest($claimed);
                $claimed = null;
            }
        }

        $this->typing($claimed, true);

        return response()->json($this->payload($claimed));
    }

    public function reply(Request $request, string $id): JsonResponse
    {
        $agentRequest = $this->own($request, $id);
        $body = $request->validate([
            'body' => ['required', 'string', 'max:'.Message::MAX_BODY, fn ($attr, $value, $fail) => trim((string) $value) === '' ? $fail('The body must not be blank.') : null],
        ])['body'];
        $clientId = self::replyClientId($agentRequest);
        $agentUser = $request->user();

        // Already answered (the worker lost the response): the same message again.
        if ($agentRequest->status === AgentRequest::DONE) {
            return $this->replied($this->existingReply($agentUser, $clientId));
        }
        if ($agentRequest->status !== AgentRequest::CLAIMED) {
            return response()->json(['error' => 'not_claimed'], 409);
        }

        $channel = Channel::findOrFail($agentRequest->channel_id);
        if ($this->isGone($agentRequest)) {
            return $this->gone($agentRequest);
        }

        try {
            $message = $this->poster->post($agentUser, $channel, $body, $agentRequest->thread_root_id, $clientId)
                ?? $this->existingReply($agentUser, $clientId);
        } catch (AuthorizationException|ValidationException) {
            return $this->gone($agentRequest);
        }

        // Conditional: a stale release since the claim must not be overwritten.
        if (AgentRequest::whereKey($agentRequest->id)->where('status', AgentRequest::CLAIMED)->update(['status' => AgentRequest::DONE]) === 1) {
            $this->audit->recordAgentRequest($agentRequest->setAttribute('status', AgentRequest::DONE));
        }
        $this->typing($agentRequest, false);

        return $this->replied($message);
    }

    public function fail(Request $request, string $id): JsonResponse|Response
    {
        $agentRequest = $this->own($request, $id);
        $code = $request->validate(['code' => ['required', Rule::in(['timeout', 'usage_limit', 'bad_output', 'error'])]])['code'];

        // Failing twice is harmless; failing an answered or unclaimed request is not.
        if ($agentRequest->status === AgentRequest::FAILED) {
            return response()->noContent();
        }
        if ($agentRequest->status !== AgentRequest::CLAIMED) {
            return response()->json(['error' => 'not_claimed'], 409);
        }

        $this->giveUp($agentRequest, $code);

        return response()->noContent();
    }

    /** The agent's own request only: another agent's is as good as missing. */
    private function own(Request $request, string $id): AgentRequest
    {
        return AgentRequest::where('agent_user_id', $request->user()->id)->findOrFail($id);
    }

    /** Back to the queue, or failed for good once it was tried the maximum number of times. */
    private function releaseStale(Agent $agent): void
    {
        $stale = AgentRequest::where('agent_user_id', $agent->user_id)
            ->where('status', AgentRequest::CLAIMED)
            ->where('claimed_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->orderBy('id')
            ->get();

        foreach ($stale as $request) {
            if ($request->attempts < self::MAX_ATTEMPTS) {
                AgentRequest::whereKey($request->id)->where('status', AgentRequest::CLAIMED)->update(['status' => AgentRequest::PENDING]);
            } elseif (AgentRequest::whereKey($request->id)->where('status', AgentRequest::CLAIMED)->update(['status' => AgentRequest::FAILED, 'error' => 'timeout']) === 1) {
                $request->status = AgentRequest::FAILED;
                $this->audit->recordAgentRequest($request);
                $this->note($agent, $request);
                $this->typing($request, false);
            }
        }
    }

    /** Waiting too long (the worker was down): failed with the usual note rather than answered hours late. */
    private function expirePending(Agent $agent): void
    {
        $old = AgentRequest::where('agent_user_id', $agent->user_id)
            ->where('status', AgentRequest::PENDING)
            ->where('created_at', '<', now()->subMinutes(self::EXPIRE_MINUTES))
            ->orderBy('id')
            ->get();

        foreach ($old as $request) {
            if (AgentRequest::whereKey($request->id)->where('status', AgentRequest::PENDING)->update(['status' => AgentRequest::FAILED, 'error' => 'expired']) === 1) {
                $request->status = AgentRequest::FAILED;
                $this->audit->recordAgentRequest($request);
                $this->note($agent, $request);
            }
        }
    }

    private function giveUp(AgentRequest $request, string $code): void
    {
        $request->update(['status' => AgentRequest::FAILED, 'error' => $code]);
        $this->audit->recordAgentRequest($request);
        $this->note(Agent::with('user')->findOrFail($request->agent_user_id), $request);
        $this->typing($request, false);
    }

    /** The question or its thread was deleted, or the agent can no longer post there: nothing is posted. */
    private function gone(AgentRequest $request): JsonResponse
    {
        $request->update(['status' => AgentRequest::FAILED, 'error' => 'gone']);
        $this->audit->recordAgentRequest($request);
        $this->typing($request, false);

        return response()->json(['error' => 'gone'], 409);
    }

    private function isGone(AgentRequest $request): bool
    {
        return Message::whereIn('id', array_filter([$request->message_id, $request->thread_root_id]))
            ->whereNotNull('deleted_at')->exists();
    }

    /** A note that cannot be posted (the agent left the channel) must not turn a failure report into an error. */
    private function note(Agent $agent, AgentRequest $request): void
    {
        // Nobody left to read it: the question or its thread is deleted.
        if ($this->isGone($request)) {
            return;
        }
        try {
            $this->notes->post($agent, $request->load('requester', 'channel'), 'failed');
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** A hint only: Reverb being down must not fail the claim or the reply. */
    private function typing(AgentRequest $request, bool $typing): void
    {
        try {
            AgentTyping::dispatch($request->channel_id, $request->agent_user_id, $request->thread_root_id, $typing);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function replyClientId(AgentRequest $request): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, "reply:{$request->id}")->toString();
    }

    private function existingReply(User $agentUser, string $clientId): Message
    {
        return Message::where('user_id', $agentUser->id)->where('client_id', $clientId)->firstOrFail();
    }

    private function replied(Message $message): JsonResponse
    {
        return (new MessageResource($message->refreshForDisplay()))->response()->setStatusCode(201);
    }

    /** @return array<string, mixed> */
    private function payload(AgentRequest $request): array
    {
        $channel = Channel::findOrFail($request->channel_id);
        $message = Message::query()->forDisplay()->findOrFail($request->message_id);
        $agent = Agent::findOrFail($request->agent_user_id);
        $requester = $request->requester;

        return [
            'id' => $request->id,
            'kind' => $message->parent_id !== null ? 'thread' : ($channel->isDirect() ? 'dm' : 'channel'),
            'channel' => ['id' => $channel->id, 'name' => $channel->name, 'kind' => $channel->kind],
            'requester' => ['id' => $requester->id, 'name' => $requester->name],
            // Claudette's memory is for her owner alone, face to face.
            'memory_allowed' => $agent->slug === Agent::CLAUDETTE
                && $channel->kind === Channel::KIND_DM
                && $agent->owner_user_id !== null
                && $request->requester_id === $agent->owner_user_id,
            'context' => AgentContext::for($request),
            'message' => Arr::only(AgentContext::entry($message), ['author', 'at', 'body', 'files']),
        ];
    }
}

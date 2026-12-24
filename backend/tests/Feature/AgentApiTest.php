<?php

use App\Events\AgentTyping;
use App\Models\Agent;
use App\Models\AgentRequest;
use App\Models\Channel;
use App\Models\Message;
use App\Models\User;
use App\Services\MessagePoster;
use Database\Seeders\DefaultWorkspaceSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Ramsey\Uuid\Uuid;

beforeEach(function () {
    $this->seed(DefaultWorkspaceSeeder::class);
    $this->owner = User::factory()->create(['name' => 'Olivia Owner', 'email' => 'owner@example.test']);
    $this->alice = User::factory()->create(['name' => 'Alice Asker']);
    config(['slax.agents.claudette_owner_email' => 'owner@example.test']);
    $this->artisan('slax:agents:install')->assertExitCode(0);
    $this->claudette = Agent::bySlug(Agent::CLAUDETTE);
    $this->general = Agent::bySlug(Agent::GENERAL);
});

function asAgent(Agent $agent, array $abilities = ['agent']): void
{
    Sanctum::actingAs($agent->user, $abilities);
}

/** A message from a person, then the queued request it produced (through the real router). */
function ask(User $user, Channel $channel, string $body, Agent $agent, ?int $parentId = null): AgentRequest
{
    $id = asUser($user)->postJson("/api/v1/channels/{$channel->id}/messages", [
        'body' => $body, 'client_id' => (string) Str::uuid(), 'parent_id' => $parentId,
    ])->assertCreated()->json('id');

    return AgentRequest::where('agent_user_id', $agent->user_id)->where('message_id', $id)->sole();
}

/** A message from a person, without involving the agents. */
function speak(User $user, Channel $channel, string $body, ?int $parentId = null): Message
{
    $id = asUser($user)->postJson("/api/v1/channels/{$channel->id}/messages", [
        'body' => $body, 'client_id' => (string) Str::uuid(), 'parent_id' => $parentId,
    ])->assertCreated()->json('id');

    return Message::findOrFail($id);
}

function directChannel(User $a, User $b, string $kind = Channel::KIND_DM): Channel
{
    $channel = Channel::factory()->dm($kind)->create();
    $channel->addMember($a);
    $channel->addMember($b);

    return $channel;
}

test('a session user cannot call the agent API', function () {
    asUser($this->alice)->postJson('/api/v1/agent/requests/claim')->assertForbidden();
});

test('a token without the agent ability gets 403', function () {
    asAgent($this->general, ['read']);

    $this->postJson('/api/v1/agent/requests/claim')->assertForbidden();
});

test('a person with a token cannot call the agent API', function () {
    Sanctum::actingAs($this->alice, ['agent']);

    $this->postJson('/api/v1/agent/requests/claim')->assertForbidden();
});

test('claim returns the oldest pending request with its context', function () {
    $channel = publicChannel($this->alice);
    $first = ask($this->alice, $channel, '@General first question', $this->general);
    ask($this->alice, $channel, '@General second question', $this->general);
    asAgent($this->general);

    $response = $this->postJson('/api/v1/agent/requests/claim')->assertOk();

    $response->assertJsonPath('id', $first->id)
        ->assertJsonPath('kind', 'channel')
        ->assertJsonPath('channel.id', $channel->id)
        ->assertJsonPath('channel.kind', Channel::KIND_PUBLIC)
        ->assertJsonPath('requester', ['id' => $this->alice->id, 'name' => 'Alice Asker'])
        ->assertJsonPath('memory_allowed', false)
        ->assertJsonPath('message.author', 'Alice Asker')
        ->assertJsonPath('message.body', '@General first question')
        ->assertJsonPath('message.files', [])
        ->assertJsonCount(1, 'context')
        ->assertJsonPath('context.0.author', 'Alice Asker')
        ->assertJsonPath('context.0.is_agent', false)
        ->assertJsonPath('context.0.body', '@General first question');
    expect($response->json('context.0.at'))->toBeString()
        ->and($first->fresh())->status->toBe(AgentRequest::CLAIMED)
        ->attempts->toBe(1)
        ->claimed_at->not->toBeNull();
});

test('memory is allowed only for Claudette in a one-to-one DM with her owner', function () {
    $dm = directChannel($this->owner, $this->claudette->user);
    $inDm = ask($this->owner, $dm, 'hello', $this->claudette);
    $group = directChannel($this->owner, $this->claudette->user, Channel::KIND_GROUP_DM);
    $group->addMember($this->alice);
    $inGroup = ask($this->owner, $group, '@Claudette hello', $this->claudette);
    $room = publicChannel($this->owner);
    $inRoom = ask($this->owner, $room, '@Claudette hello', $this->claudette);
    asAgent($this->claudette);

    $this->postJson('/api/v1/agent/requests/claim')->assertOk()
        ->assertJsonPath('id', $inDm->id)->assertJsonPath('kind', 'dm')->assertJsonPath('memory_allowed', true);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk()
        ->assertJsonPath('id', $inGroup->id)->assertJsonPath('kind', 'dm')->assertJsonPath('memory_allowed', false);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk()
        ->assertJsonPath('id', $inRoom->id)->assertJsonPath('memory_allowed', false);
});

test('General never gets memory, even in a DM with the owner', function () {
    $dm = directChannel($this->owner, $this->general->user);
    ask($this->owner, $dm, 'hello', $this->general);
    asAgent($this->general);

    $this->postJson('/api/v1/agent/requests/claim')->assertOk()->assertJsonPath('memory_allowed', false);
});

test('context keeps the last messages, oldest first, cut and without deleted ones', function () {
    $this->general->update(['context_messages' => 3]);
    $channel = publicChannel($this->alice);
    speak($this->alice, $channel, 'too old');
    speak($this->alice, $channel, 'older');
    $gone = speak($this->alice, $channel, 'deleted one');
    asUser($this->alice)->deleteJson("/api/v1/messages/{$gone->id}")->assertOk();
    speak($this->alice, $channel, str_repeat('x', 2500));
    ask($this->alice, $channel, '@General now', $this->general);
    asAgent($this->general);

    $context = $this->postJson('/api/v1/agent/requests/claim')->assertOk()->json('context');

    expect(array_column($context, 'body'))->toBe([
        'older', str_repeat('x', 2000).'…', '@General now',
    ]);
});

test('a request in a thread gets the thread as context', function () {
    $channel = publicChannel($this->alice);
    $root = speak($this->alice, $channel, 'root');
    speak($this->alice, $channel, 'unrelated top level');
    speak($this->alice, $channel, 'a reply', $root->id);
    ask($this->alice, $channel, '@General in thread', $this->general, $root->id);
    asAgent($this->general);

    $response = $this->postJson('/api/v1/agent/requests/claim')->assertOk()->assertJsonPath('kind', 'thread');

    expect(array_column($response->json('context'), 'body'))->toBe(['root', 'a reply', '@General in thread']);
});

test('claim returns 204 when empty', function () {
    asAgent($this->general);

    $this->postJson('/api/v1/agent/requests/claim')->assertNoContent();
});

test('an agent claims only its own requests', function () {
    $channel = publicChannel($this->owner);
    ask($this->owner, $channel, '@Claudette hi', $this->claudette);
    asAgent($this->general);

    $this->postJson('/api/v1/agent/requests/claim')->assertNoContent();
});

test('concurrent claims get distinct requests', function () {
    $channel = publicChannel($this->alice);
    ask($this->alice, $channel, '@General one', $this->general);
    ask($this->alice, $channel, '@General two', $this->general);
    asAgent($this->general);

    $a = $this->postJson('/api/v1/agent/requests/claim')->assertOk()->json('id');
    $b = $this->postJson('/api/v1/agent/requests/claim')->assertOk()->json('id');

    expect($a)->not->toBe($b);
    $this->postJson('/api/v1/agent/requests/claim')->assertNoContent();
});

test('a stale claim returns to pending, then fails with a note after 2 attempts', function () {
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General slow', $this->general);
    asAgent($this->general);

    $this->postJson('/api/v1/agent/requests/claim')->assertOk();
    $this->travel(7)->minutes();
    // Back to pending, then claimed again: attempt 2.
    $this->postJson('/api/v1/agent/requests/claim')->assertOk()->assertJsonPath('id', $request->id);
    expect($request->fresh()->attempts)->toBe(2);

    $this->travel(7)->minutes();
    $this->postJson('/api/v1/agent/requests/claim')->assertNoContent();

    $request->refresh();
    expect($request->status)->toBe(AgentRequest::FAILED)->and($request->error)->toBe('timeout');
    $note = Message::where('user_id', $this->general->user_id)->sole();
    expect($note->parent_id)->toBe($request->thread_root_id)
        ->and($note->body)->toBe(__('agents.failed', [], 'en'));
});

test('a fresh claim is not taken back', function () {
    $channel = publicChannel($this->alice);
    ask($this->alice, $channel, '@General quick', $this->general);
    asAgent($this->general);

    $this->postJson('/api/v1/agent/requests/claim')->assertOk();
    $this->travel(5)->minutes();

    $this->postJson('/api/v1/agent/requests/claim')->assertNoContent();
});

test('claim broadcasts agent.typing', function () {
    Event::fake([AgentTyping::class]);
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General typing?', $this->general);
    asAgent($this->general);

    $this->postJson('/api/v1/agent/requests/claim')->assertOk();

    Event::assertDispatched(AgentTyping::class, fn (AgentTyping $e) => $e->channelId === $channel->id
        && $e->broadcastAs() === 'agent.typing'
        && $e->broadcastWith() === ['user_id' => $this->general->user_id, 'parent_id' => $request->thread_root_id, 'typing' => true]
        && $e->broadcastOn()[0]->name === "private-channel.{$channel->id}");
});

test('reply posts in the thread as the agent and marks done', function () {
    Event::fake([AgentTyping::class]);
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General hello', $this->general);
    asAgent($this->general);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();

    $response = $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => 'Hi Alice'])->assertCreated();

    $response->assertJsonPath('body', 'Hi Alice')->assertJsonPath('user.id', $this->general->user_id)
        ->assertJsonPath('parent_id', $request->thread_root_id);
    expect($request->fresh()->status)->toBe(AgentRequest::DONE);
    Event::assertDispatched(AgentTyping::class, fn (AgentTyping $e) => $e->typing === false);
});

test('reply in a DM posts in the conversation', function () {
    $dm = directChannel($this->alice, $this->general->user);
    $request = ask($this->alice, $dm, 'hello', $this->general);
    asAgent($this->general);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();

    $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => 'Hi'])
        ->assertCreated()->assertJsonPath('parent_id', null);
});

test('replying twice posts once', function () {
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General hello', $this->general);
    asAgent($this->general);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();

    $first = $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => 'Hi'])->assertCreated()->json('id');
    $second = $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => 'Hi'])->assertCreated()->json('id');

    expect($second)->toBe($first)
        ->and(Message::where('user_id', $this->general->user_id)->count())->toBe(1)
        ->and($request->fresh()->status)->toBe(AgentRequest::DONE);
});

test('a reply replayed after the post committed returns the message and keeps done', function () {
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General hello', $this->general);
    asAgent($this->general);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();
    // The worker's first reply committed the message, but the request was not marked (crash).
    $posted = app(MessagePoster::class)->post(
        $this->general->user, $channel, 'Hi', $request->thread_root_id,
        Uuid::uuid5(Uuid::NAMESPACE_URL, "reply:{$request->id}")->toString(),
    );

    $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => 'Hi'])
        ->assertCreated()->assertJsonPath('id', $posted->id);

    expect($request->fresh()->status)->toBe(AgentRequest::DONE);
});

test('reply to a request that is not claimed answers 409', function () {
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General hello', $this->general);
    asAgent($this->general);

    $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => 'Hi'])
        ->assertStatus(409)->assertJsonPath('error', 'not_claimed');
});

test('reply validates the body', function () {
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General hello', $this->general);
    asAgent($this->general);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();

    $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => ''])->assertUnprocessable();
    $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => "  \n "])->assertUnprocessable();
    $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => str_repeat('a', Message::MAX_BODY + 1)])->assertUnprocessable();
    expect($request->fresh()->status)->toBe(AgentRequest::CLAIMED);
});

test('another agent cannot reply to or fail a request', function () {
    $channel = publicChannel($this->owner);
    $request = ask($this->owner, $channel, '@Claudette hello', $this->claudette);
    asAgent($this->claudette);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();
    asAgent($this->general);

    $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => 'Hi'])->assertNotFound();
    $this->postJson("/api/v1/agent/requests/{$request->id}/fail", ['code' => 'error'])->assertNotFound();
    $this->postJson('/api/v1/agent/requests/999999/reply', ['body' => 'Hi'])->assertNotFound();
});

test('reply after the channel was deleted answers 404 as the request went with it', function () {
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General hello', $this->general);
    asAgent($this->general);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();
    $channel->delete();

    $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => 'Hi'])->assertNotFound();
});

test('reply after the message was deleted answers 409 gone and posts nothing', function () {
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General hello', $this->general);
    asAgent($this->general);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();
    asUser($this->alice)->deleteJson("/api/v1/messages/{$request->message_id}")->assertOk();
    asAgent($this->general);

    $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => 'Hi'])
        ->assertStatus(409)->assertJsonPath('error', 'gone');

    expect($request->fresh())->status->toBe(AgentRequest::FAILED)->error->toBe('gone')
        ->and(Message::where('user_id', $this->general->user_id)->count())->toBe(0);
});

test('reply after the agent was removed from the channel answers 409 gone', function () {
    $channel = privateChannel($this->alice);
    $channel->addMember($this->general->user);
    $request = ask($this->alice, $channel, '@General hello', $this->general);
    asAgent($this->general);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();
    $channel->members()->detach($this->general->user_id);

    $this->postJson("/api/v1/agent/requests/{$request->id}/reply", ['body' => 'Hi'])
        ->assertStatus(409)->assertJsonPath('error', 'gone');

    expect($request->fresh()->status)->toBe(AgentRequest::FAILED)
        ->and(Message::where('user_id', $this->general->user_id)->count())->toBe(0);
});

test('fail posts the failure note', function () {
    Event::fake([AgentTyping::class]);
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General hello', $this->general);
    asAgent($this->general);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();

    $this->postJson("/api/v1/agent/requests/{$request->id}/fail", ['code' => 'timeout'])->assertNoContent();

    expect($request->fresh())->status->toBe(AgentRequest::FAILED)->error->toBe('timeout');
    $note = Message::where('user_id', $this->general->user_id)->sole();
    expect($note->body)->toBe(__('agents.failed', [], 'en'))->and($note->parent_id)->toBe($request->thread_root_id);
    Event::assertDispatched(AgentTyping::class, fn (AgentTyping $e) => $e->typing === false);
});

test('fail validates the code and the status', function () {
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General hello', $this->general);
    asAgent($this->general);

    $this->postJson("/api/v1/agent/requests/{$request->id}/fail", ['code' => 'error'])
        ->assertStatus(409)->assertJsonPath('error', 'not_claimed');
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();
    $this->postJson("/api/v1/agent/requests/{$request->id}/fail", ['code' => 'nope'])->assertUnprocessable();
    $this->postJson("/api/v1/agent/requests/{$request->id}/fail", ['code' => 'bad_output'])->assertNoContent();
    // Failing twice is harmless and posts no second note.
    $this->postJson("/api/v1/agent/requests/{$request->id}/fail", ['code' => 'bad_output'])->assertNoContent();

    expect(Message::where('user_id', $this->general->user_id)->count())->toBe(1);
});

test('an agent signed in by session, without a token, gets 403', function () {
    asUser($this->general->user)->postJson('/api/v1/agent/requests/claim')->assertForbidden();
});

test('a banned agent token is refused', function () {
    $this->general->user->forceFill(['banned_at' => now()])->save();
    asAgent($this->general);

    $this->postJson('/api/v1/agent/requests/claim')->assertForbidden()->assertJsonPath('error', 'account_banned');
});

test('claim skips and fails a request whose thread root was deleted', function () {
    $channel = publicChannel($this->alice);
    $root = speak($this->alice, $channel, 'root');
    $gone = ask($this->alice, $channel, '@General in thread', $this->general, $root->id);
    $kept = ask($this->alice, $channel, '@General other', $this->general);
    asUser($this->alice)->deleteJson("/api/v1/messages/{$root->id}")->assertOk();
    asAgent($this->general);

    $this->postJson('/api/v1/agent/requests/claim')->assertOk()->assertJsonPath('id', $kept->id);

    expect($gone->fresh())->status->toBe(AgentRequest::FAILED)->error->toBe('gone');
});

test('an agent token cannot call the people API', function () {
    $channel = publicChannel($this->alice);
    $channel->addMember($this->general->user);
    asAgent($this->general);

    $this->getJson('/api/v1/channels')->assertForbidden();
    $this->getJson("/api/v1/channels/{$channel->id}/messages")->assertForbidden();
    $this->postJson("/api/v1/channels/{$channel->id}/messages", ['body' => 'hi', 'client_id' => (string) Str::uuid()])->assertForbidden();
    $this->getJson('/api/v1/users')->assertForbidden();
    $this->getJson('/api/v1/admin/status')->assertForbidden();
});

test('a person with a real access token cannot call the people API', function () {
    $token = $this->alice->createToken('x', ['*'])->plainTextToken;

    $this->withToken($token)->getJson('/api/v1/channels')->assertForbidden();
});

test('a person with a session still uses the people API', function () {
    asUser($this->alice)->getJson('/api/v1/channels')->assertOk();
});

test('a thread context is the root and the last replies only, up to the message', function () {
    $channel = publicChannel($this->alice);
    $root = speak($this->alice, $channel, 'root');
    foreach (range(1, 25) as $i) {
        speak($this->alice, $channel, "reply $i", $root->id);
    }
    ask($this->alice, $channel, '@General in thread', $this->general, $root->id);
    speak($this->alice, $channel, 'reply after', $root->id);
    asAgent($this->general);

    $context = $this->postJson('/api/v1/agent/requests/claim')->assertOk()->json('context');

    $bodies = array_column($context, 'body');
    expect($bodies)->toHaveCount(21)
        ->and($bodies[0])->toBe('root')
        ->and($bodies[1])->toBe('reply 7')
        ->and($bodies[19])->toBe('reply 25')
        ->and($bodies[20])->toBe('@General in thread');
});

test('a pending request older than 60 minutes expires with the failed note at claim time', function () {
    $channel = publicChannel($this->alice);
    $old = ask($this->alice, $channel, '@General old', $this->general);
    $this->travel(61)->minutes();
    $fresh = ask($this->alice, $channel, '@General fresh', $this->general);
    asAgent($this->general);

    $this->postJson('/api/v1/agent/requests/claim')->assertOk()->assertJsonPath('id', $fresh->id);

    $old->refresh();
    expect($old->status)->toBe(AgentRequest::FAILED)->and($old->error)->toBe('expired');
    $note = Message::where('user_id', $this->general->user_id)->sole();
    expect($note->parent_id)->toBe($old->thread_root_id)->and($note->body)->toBe(__('agents.failed', [], 'en'));
});

test('a pending request younger than 60 minutes is still claimed', function () {
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General waiting', $this->general);
    $this->travel(59)->minutes();
    asAgent($this->general);

    $this->postJson('/api/v1/agent/requests/claim')->assertOk()->assertJsonPath('id', $request->id);
});

test('a failure posts no note when the question is gone', function () {
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General doomed', $this->general);
    asAgent($this->general);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();
    asUser($this->alice)->deleteJson("/api/v1/messages/{$request->message_id}")->assertOk();
    asAgent($this->general);

    $this->postJson("/api/v1/agent/requests/{$request->id}/fail", ['code' => 'error'])->assertNoContent();

    expect($request->fresh()->status)->toBe(AgentRequest::FAILED)
        ->and(Message::where('user_id', $this->general->user_id)->count())->toBe(0);
});

test('an expiry posts no note when the thread root is gone', function () {
    $channel = publicChannel($this->alice);
    $root = speak($this->alice, $channel, 'root');
    $request = ask($this->alice, $channel, '@General in thread', $this->general, $root->id);
    $this->travel(61)->minutes();
    $root->forceFill(['deleted_at' => now()])->save();
    asAgent($this->general);

    $this->postJson('/api/v1/agent/requests/claim')->assertNoContent();

    expect(Message::where('user_id', $this->general->user_id)->count())->toBe(0);
});

test('a stale give-up posts no note when the question is gone', function () {
    $channel = publicChannel($this->alice);
    $request = ask($this->alice, $channel, '@General slow', $this->general);
    asAgent($this->general);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();
    $this->travel(7)->minutes();
    $this->postJson('/api/v1/agent/requests/claim')->assertOk();
    $this->travel(7)->minutes();
    Message::whereKey($request->message_id)->update(['deleted_at' => now()]);

    $this->postJson('/api/v1/agent/requests/claim')->assertNoContent();

    expect($request->fresh()->error)->toBe('timeout')
        ->and(Message::where('user_id', $this->general->user_id)->count())->toBe(0);
});

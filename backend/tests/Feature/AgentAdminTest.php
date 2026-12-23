<?php

use App\Models\Agent;
use App\Models\AgentRequest;
use App\Models\AuditLog;
use App\Models\Message;
use App\Models\User;
use App\Services\AuditLogger;
use Database\Seeders\DefaultWorkspaceSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(DefaultWorkspaceSeeder::class);
    $this->admin = User::factory()->admin()->create(['name' => 'Ada Admin']);
    $this->alice = User::factory()->create(['name' => 'Alice Asker']);
    config(['slax.agents.claudette_owner_email' => $this->admin->email]);
    $this->artisan('slax:agents:install')->assertExitCode(0);
    $this->claudette = Agent::bySlug(Agent::CLAUDETTE);
    $this->general = Agent::bySlug(Agent::GENERAL);
});

/** A queued request row for $agent in $status, created $createdAt. */
function agentRow(Agent $agent, User $requester, string $status, ?Carbon $createdAt = null): AgentRequest
{
    $channel = publicChannel($requester, 'room-'.Str::random(6));
    $message = Message::factory()->create(['channel_id' => $channel->id, 'user_id' => $requester->id]);

    return AgentRequest::create([
        'agent_user_id' => $agent->user_id,
        'message_id' => $message->id,
        'channel_id' => $channel->id,
        'requester_id' => $requester->id,
        'status' => $status,
        'created_at' => $createdAt ?? now(),
        'updated_at' => $createdAt ?? now(),
    ]);
}

/** A message from a person to the agent in a fresh public channel, through the real router. */
function mentionAgent(User $user, string $mention, string $body = 'a secret question'): array
{
    $channel = publicChannel($user, 'ask-'.Str::random(6));
    $id = asUser($user)->postJson("/api/v1/channels/{$channel->id}/messages", [
        'body' => "$mention $body", 'client_id' => (string) Str::uuid(),
    ])->assertCreated()->json('id');
    app('auth')->forgetGuards();

    return [$channel, $id];
}

test('admin lists agents with today\'s counts', function () {
    $yesterday = Carbon::now('Asia/Jerusalem')->startOfDay()->utc()->subMinute();
    agentRow($this->general, $this->alice, AgentRequest::PENDING);
    agentRow($this->general, $this->alice, AgentRequest::CLAIMED);
    agentRow($this->general, $this->alice, AgentRequest::DONE);
    agentRow($this->general, $this->alice, AgentRequest::DONE);
    agentRow($this->general, $this->alice, AgentRequest::FAILED);
    agentRow($this->general, $this->alice, AgentRequest::REFUSED);
    agentRow($this->general, $this->alice, AgentRequest::DONE, $yesterday);
    agentRow($this->claudette, $this->admin, AgentRequest::DONE);
    $this->claudette->update(['enabled' => false]);

    $response = asUser($this->admin)->getJson('/api/v1/admin/agents')->assertOk();

    expect($response->json())->toBe([
        ['slug' => 'general', 'name' => 'General Claude', 'enabled' => true, 'today' => ['pending' => 2, 'done' => 2, 'failed' => 1, 'refused' => 1]],
        ['slug' => 'claudette', 'name' => 'Claudette', 'enabled' => false, 'today' => ['pending' => 0, 'done' => 1, 'failed' => 0, 'refused' => 0]],
    ]);
});

test('toggle is audited and idempotent', function () {
    asUser($this->admin)->postJson('/api/v1/admin/agents/general/enabled', ['enabled' => false])
        ->assertOk()
        ->assertJsonPath('slug', 'general')
        ->assertJsonPath('enabled', false)
        ->assertJsonPath('today', ['pending' => 0, 'done' => 0, 'failed' => 0, 'refused' => 0]);
    expect($this->general->fresh()->enabled)->toBeFalse();

    asUser($this->admin)->postJson('/api/v1/admin/agents/general/enabled', ['enabled' => false])
        ->assertOk()->assertJsonPath('enabled', false);
    expect(AuditLog::count())->toBe(1);
    $audit = AuditLog::sole();
    expect($audit->action)->toBe('agent.toggled')
        ->and($audit->actor_id)->toBe($this->admin->id)
        ->and($audit->target_type)->toBe('agent')
        ->and($audit->target_id)->toBe($this->general->user_id);

    asUser($this->admin)->postJson('/api/v1/admin/agents/general/enabled', ['enabled' => true])
        ->assertOk()->assertJsonPath('enabled', true);
    expect(AuditLog::where('action', 'agent.toggled')->count())->toBe(2);
});

test('toggle validates the flag and refuses an unknown slug', function () {
    asUser($this->admin)->postJson('/api/v1/admin/agents/general/enabled', [])->assertUnprocessable();
    asUser($this->admin)->postJson('/api/v1/admin/agents/nobody/enabled', ['enabled' => true])->assertNotFound();
});

test('non-admin gets 403 on the agent routes', function () {
    asUser($this->alice)->getJson('/api/v1/admin/agents')->assertForbidden();
    asUser($this->alice)->postJson('/api/v1/admin/agents/general/enabled', ['enabled' => false])->assertForbidden();
    asUser($this->alice)->postJson('/api/v1/admin/agents/nobody/enabled', ['enabled' => false])->assertForbidden();

    expect($this->general->fresh()->enabled)->toBeTrue()->and(AuditLog::count())->toBe(0);
});

test('each request outcome writes one audit row without message text', function () {
    // Refused: the agent is off.
    $this->claudette->update(['enabled' => false]);
    [$offChannel, $offMessage] = mentionAgent($this->admin, '@Claudette');
    $refused = AgentRequest::where('message_id', $offMessage)->sole();
    $this->claudette->update(['enabled' => true]);

    // Done, failed, and failed because the question was deleted: through the agent API.
    [$doneChannel, $doneMessage] = mentionAgent($this->alice, '@General');
    [, $failMessage] = mentionAgent($this->alice, '@General');
    [, $goneMessage] = mentionAgent($this->alice, '@General');
    $done = AgentRequest::where('message_id', $doneMessage)->sole();
    $failed = AgentRequest::where('message_id', $failMessage)->sole();
    $gone = AgentRequest::where('message_id', $goneMessage)->sole();
    expect(AuditLog::where('target_type', 'agent_request')->count())->toBe(1);

    Sanctum::actingAs($this->general->user, ['agent']);
    $this->postJson('/api/v1/agent/requests/claim')->assertOk()->assertJsonPath('id', $done->id);
    $this->postJson("/api/v1/agent/requests/{$done->id}/reply", ['body' => 'the answer is 42'])->assertCreated();
    $this->postJson("/api/v1/agent/requests/{$done->id}/reply", ['body' => 'the answer is 42'])->assertCreated();
    $this->postJson('/api/v1/agent/requests/claim')->assertOk()->assertJsonPath('id', $failed->id);
    $this->postJson("/api/v1/agent/requests/{$failed->id}/fail", ['code' => 'error'])->assertNoContent();
    $this->postJson("/api/v1/agent/requests/{$failed->id}/fail", ['code' => 'error'])->assertNoContent();
    Message::whereKey($goneMessage)->update(['deleted_at' => now()]);
    $this->postJson('/api/v1/agent/requests/claim')->assertNoContent();

    $rows = AuditLog::where('target_type', 'agent_request')->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe([
        'agent.request_refused', 'agent.request_done', 'agent.request_failed', 'agent.request_failed',
    ])->and($rows->pluck('target_id')->all())->toBe([$refused->id, $done->id, $failed->id, $gone->id]);
    // The agent worked as itself; the refusal happened under the requester's own request.
    expect($rows[1]->actor_id)->toBe($this->general->user_id)
        ->and($rows[0]->actor_id)->toBe($this->admin->id);

    // Agent, requester and channel are those of the target row; nothing else about the message is stored.
    expect($done->fresh())->agent_user_id->toBe($this->general->user_id)
        ->requester_id->toBe($this->alice->id)
        ->channel_id->toBe($doneChannel->id);
    $dump = json_encode(AuditLog::all()->toArray());
    expect($dump)->not->toContain('secret question')->not->toContain('the answer is 42');
});

test('the audit listing labels an agent request with the agent, the requester and the channel', function () {
    $row = agentRow($this->general, $this->alice, AgentRequest::DONE);
    app(AuditLogger::class)->recordAgentRequest($row);

    $entry = asUser($this->admin)->getJson('/api/v1/admin/audit')->assertOk()->json('data.0');

    expect($entry['action'])->toBe('agent.request_done')
        ->and($entry['target']['type'])->toBe('agent_request')
        ->and($entry['target']['id'])->toBe($row->id)
        ->and($entry['target']['label'])->toBe('General Claude · Alice Asker · #'.$row->channel->name);
});

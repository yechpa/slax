<?php

use App\Models\Agent;
use App\Models\Channel;
use App\Models\Message;
use App\Models\User;
use Database\Seeders\DefaultWorkspaceSeeder;

beforeEach(function () {
    $this->seed(DefaultWorkspaceSeeder::class);
    $this->owner = User::factory()->create(['name' => 'Olivia Owner', 'email' => 'owner@example.test']);
    $this->other = User::factory()->create(['name' => 'Otto Other']);
    config(['slax.agents.claudette_owner_email' => 'owner@example.test']);
    $this->artisan('slax:agents:install')->assertExitCode(0);
    $this->claudette = Agent::bySlug(Agent::CLAUDETTE)->user;
    $this->general = Agent::bySlug(Agent::GENERAL)->user;
});

test('message user carries is_agent', function () {
    $channel = Channel::factory()->create();
    $channel->addMember($this->other);
    $channel->addMember($this->general);
    Message::factory()->create(['channel_id' => $channel->id, 'user_id' => $this->other->id]);
    Message::factory()->create(['channel_id' => $channel->id, 'user_id' => $this->general->id]);

    $messages = asUser($this->other)->getJson("/api/v1/channels/{$channel->id}/messages")->assertOk()->json('data');
    $byUser = collect($messages)->keyBy(fn ($m) => $m['user']['id']);

    expect($byUser[$this->other->id]['user']['is_agent'])->toBeFalse()
        ->and($byUser[$this->general->id]['user']['is_agent'])->toBeTrue()
        ->and(json_encode($messages))->not->toContain('agents.slax.invalid');
});

test('directory hides Claudette from others and shows her to the owner', function () {
    $names = fn (User $caller) => collect(asUser($caller)->getJson('/api/v1/users?q=claudette')->assertOk()->json())->pluck('name')->all();

    expect($names($this->other))->toBe([])
        ->and($names($this->owner))->toBe(['Claudette']);

    $item = asUser($this->owner)->getJson('/api/v1/users?q=claudette')->json(0);
    expect($item['is_agent'])->toBeTrue();
});

test('directory shows General Claude to everyone', function () {
    $items = asUser($this->other)->getJson('/api/v1/users?q=general')->assertOk()->json();

    expect($items)->toHaveCount(1)
        ->and($items[0]['is_agent'])->toBeTrue()
        ->and($items[0])->not->toHaveKey('email');
    $human = asUser($this->other)->getJson('/api/v1/users?q=olivia')->json(0);
    expect($human['is_agent'])->toBeFalse();
});

test('a DM with Claudette is refused to others (422 invalid_participants)', function () {
    asUser($this->other)->postJson('/api/v1/dms', ['user_ids' => [$this->claudette->id]])
        ->assertStatus(422)->assertJson(['error' => 'invalid_participants']);
    asUser($this->other)->postJson('/api/v1/dms', ['user_ids' => [$this->claudette->id, $this->owner->id]])
        ->assertStatus(422)->assertJson(['error' => 'invalid_participants']);
});

test('the owner can open a DM with Claudette', function () {
    $response = asUser($this->owner)->postJson('/api/v1/dms', ['user_ids' => [$this->claudette->id]])
        ->assertCreated();

    $member = collect($response->json('members'))->firstWhere('id', $this->claudette->id);
    expect($member['is_agent'])->toBeTrue()
        ->and(collect($response->json('members'))->firstWhere('id', $this->owner->id)['is_agent'])->toBeFalse();
    asUser($this->other)->postJson('/api/v1/dms', ['user_ids' => [$this->general->id]])->assertCreated();
});

test('only the owner can add Claudette to a channel or group DM', function () {
    $channel = Channel::factory()->create();
    $channel->addMember($this->other, Channel::ROLE_OWNER);
    $channel->addMember($this->owner, Channel::ROLE_OWNER);

    asUser($this->other)->postJson("/api/v1/channels/{$channel->id}/members", ['user_id' => $this->claudette->id])
        ->assertForbidden();
    expect($channel->members()->whereKey($this->claudette->id)->exists())->toBeFalse();

    asUser($this->other)->postJson("/api/v1/channels/{$channel->id}/members", ['user_id' => $this->general->id])
        ->assertCreated();
    asUser($this->owner)->postJson("/api/v1/channels/{$channel->id}/members", ['user_id' => $this->claudette->id])
        ->assertCreated();

    // Member lists of a channel she is in still show her, flagged.
    $members = asUser($this->other)->getJson("/api/v1/channels/{$channel->id}/members")->assertOk()->json();
    $byId = collect($members)->keyBy('id');
    expect($byId[$this->claudette->id]['is_agent'])->toBeTrue()
        ->and($byId[$this->other->id]['is_agent'])->toBeFalse()
        ->and(json_encode($members))->not->toContain('agents.slax.invalid');
});

test('agents lists the agents the caller may mention: General Claude for all, Claudette for her owner', function () {
    $names = fn (User $caller) => collect(asUser($caller)->getJson('/api/v1/agents')->assertOk()->json())->pluck('name')->all();

    expect($names($this->other))->toBe(['General Claude'])
        ->and($names($this->owner))->toBe(['Claudette', 'General Claude']);

    $item = asUser($this->other)->getJson('/api/v1/agents')->json(0);
    expect($item)->toHaveKeys(['id', 'name', 'avatar_url', 'is_agent'])
        ->and($item['is_agent'])->toBeTrue()
        ->and($item)->not->toHaveKey('email');
});

test('agents still lists a switched-off agent, which answers that it is off', function () {
    Agent::bySlug(Agent::GENERAL)->update(['enabled' => false]);

    expect(collect(asUser($this->other)->getJson('/api/v1/agents')->assertOk()->json())->pluck('name')->all())
        ->toBe(['General Claude']);
});

test('agents needs a signed-in person', function () {
    $this->getJson('/api/v1/agents')->assertUnauthorized();
});

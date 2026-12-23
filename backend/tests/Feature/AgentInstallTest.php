<?php

use App\Jobs\SendPushNotification;
use App\Models\Agent;
use App\Models\Channel;
use App\Models\User;
use App\Services\PresenceService;
use Database\Seeders\DefaultWorkspaceSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DefaultWorkspaceSeeder::class);
    expect((int) config('database.redis.default.database'))->toBe(15);
    Redis::connection()->flushdb();
    $this->owner = User::factory()->create(['email' => 'owner@example.test']);
    config(['slax.agents.claudette_owner_email' => 'Owner@Example.test']);
});

test('install creates both agents once', function () {
    $this->artisan('slax:agents:install')->assertExitCode(0);
    $this->artisan('slax:agents:install')->assertExitCode(0);

    expect(User::where('account_type', 'agent')->count())->toBe(2);
    $claudette = Agent::bySlug(Agent::CLAUDETTE);
    $general = Agent::bySlug(Agent::GENERAL);
    expect($claudette->owner_user_id)->toBe($this->owner->id)
        ->and($claudette->context_messages)->toBe(50)
        ->and($general->context_messages)->toBe(20)
        ->and($general->owner_user_id)->toBeNull()
        ->and($claudette->user->name)->toBe('Claudette')
        ->and($general->user->name)->toBe('General Claude')
        ->and($general->user->isAgent())->toBeTrue()
        ->and($general->user->google_sub)->toBeNull()
        ->and($claudette->user->avatar_url)->toBe('/agents/claudette.svg');
});

test('install creates General Claude alone, with a warning, when the owner e-mail is unset', function () {
    config(['slax.agents.claudette_owner_email' => null]);

    $this->artisan('slax:agents:install')->expectsOutputToContain('Claudette skipped')->assertExitCode(0);

    expect(User::where('account_type', 'agent')->count())->toBe(1)
        ->and(Agent::bySlug(Agent::GENERAL))->not->toBeNull()
        ->and(Agent::bySlug(Agent::CLAUDETTE))->toBeNull();
});

test('install creates General Claude alone, with a warning, when the owner e-mail is unknown', function () {
    config(['slax.agents.claudette_owner_email' => 'nobody@example.test']);

    $this->artisan('slax:agents:install')->expectsOutputToContain('Claudette skipped')->assertExitCode(0);

    expect(User::where('account_type', 'agent')->count())->toBe(1)
        ->and(Agent::bySlug(Agent::CLAUDETTE))->toBeNull();
});

test('install adds Claudette later once her owner exists', function () {
    config(['slax.agents.claudette_owner_email' => null]);
    $this->artisan('slax:agents:install')->assertExitCode(0);
    config(['slax.agents.claudette_owner_email' => 'owner@example.test']);

    $this->artisan('slax:agents:install')->assertExitCode(0);

    expect(User::where('account_type', 'agent')->count())->toBe(2)
        ->and(Agent::bySlug(Agent::CLAUDETTE)->owner_user_id)->toBe($this->owner->id);
});

test('token prints a token with the agent ability and revokes the old one', function () {
    $this->artisan('slax:agents:install')->assertExitCode(0);

    $this->artisan('slax:agents:token general')->assertExitCode(0);
    $this->artisan('slax:agents:token general')->assertExitCode(0);

    $rows = DB::table('personal_access_tokens')->get();
    expect($rows)->toHaveCount(1)
        ->and(json_decode($rows[0]->abilities, true))->toBe(['agent'])
        ->and($rows[0]->name)->toBe('worker')
        ->and($rows[0]->tokenable_id)->toBe(Agent::bySlug('general')->user_id);
});

test('agents are kept by the demo reset', function () {
    config(['slax.demo.reset_enabled' => true]);
    $this->artisan('slax:agents:install')->assertExitCode(0);

    $this->artisan('slax:demo-reset --force')->assertExitCode(0);

    expect(User::where('account_type', 'agent')->count())->toBe(2)
        ->and(Agent::count())->toBe(2);
});

test('agents get no push and no presence', function () {
    Queue::fake();
    enablePush();
    $this->artisan('slax:agents:install')->assertExitCode(0);
    $general = Agent::bySlug(Agent::GENERAL)->user;
    $author = User::factory()->create(['name' => 'Alice Martin']);
    $bob = User::factory()->create(['name' => 'Bob Stone']);
    $channel = Channel::factory()->create(['name' => 'room']);
    foreach ([$author, $bob, $general] as $member) {
        $channel->addMember($member);
    }
    $agentDevice = device($general);
    $bobDevice = device($bob);
    app(PresenceService::class)->heartbeat($general->id, true);

    asUser($author)->postJson("/api/v1/channels/{$channel->id}/messages", [
        'body' => 'hello @General Claude and @Bob Stone', 'client_id' => (string) Str::uuid(),
    ])->assertCreated();

    $pushedTo = Queue::pushed(SendPushNotification::class)->map(fn ($job) => $job->subscriptionId)->all();
    expect($pushedTo)->toBe([$bobDevice->id])
        ->and($pushedTo)->not->toContain($agentDevice->id)
        ->and(app(PresenceService::class)->stateOf($general->id))->toBe('offline');
});

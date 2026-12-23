<?php

use App\Models\Agent;
use App\Models\AgentRequest;
use App\Models\Channel;
use App\Models\Message;
use App\Models\User;
use App\Services\Agents\AgentNotes;
use App\Services\MessagePoster;
use Database\Seeders\DefaultWorkspaceSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DefaultWorkspaceSeeder::class);
    $this->owner = User::factory()->create(['name' => 'Olivia Owner', 'email' => 'owner@example.test']);
    $this->alice = User::factory()->create(['name' => 'Alice Asker']);
    config(['slax.agents.claudette_owner_email' => 'owner@example.test']);
    $this->artisan('slax:agents:install')->assertExitCode(0);
    $this->claudette = Agent::bySlug(Agent::CLAUDETTE);
    $this->general = Agent::bySlug(Agent::GENERAL);
});

/** A message sent through the API, as a person would. */
function say(User $user, Channel $channel, string $body, ?int $parentId = null): Message
{
    $id = asUser($user)->postJson("/api/v1/channels/{$channel->id}/messages", [
        'body' => $body, 'client_id' => (string) Str::uuid(), 'parent_id' => $parentId,
    ])->assertCreated()->json('id');

    return Message::findOrFail($id);
}

function dmWith(User $a, User $b, string $kind = Channel::KIND_DM): Channel
{
    $channel = Channel::factory()->dm($kind)->create();
    $channel->addMember($a);
    $channel->addMember($b);

    return $channel;
}

function requestsFor(Agent $agent)
{
    return AgentRequest::where('agent_user_id', $agent->user_id);
}

test('mention in a public channel queues and joins the agent', function () {
    $channel = publicChannel($this->alice);

    $message = say($this->alice, $channel, '@General what is a mutex?');

    $request = requestsFor($this->general)->sole();
    expect($request->status)->toBe(AgentRequest::PENDING)
        ->and($request->message_id)->toBe($message->id)
        ->and($request->channel_id)->toBe($channel->id)
        ->and($request->requester_id)->toBe($this->alice->id)
        ->and($request->thread_root_id)->toBe($message->id)
        ->and($channel->hasMember($this->general->user))->toBeTrue();
});

test('mention in a private channel the agent is not in queues nothing', function () {
    $channel = privateChannel($this->alice);

    say($this->alice, $channel, '@General hello');

    expect(AgentRequest::count())->toBe(0)
        ->and($channel->hasMember($this->general->user))->toBeFalse();
});

test('every message in a one-to-one DM queues', function () {
    $dm = dmWith($this->alice, $this->general->user);

    say($this->alice, $dm, 'no mention needed');
    say($this->alice, $dm, 'nor here');

    $requests = requestsFor($this->general)->get();
    expect($requests)->toHaveCount(2)
        ->and($requests->pluck('thread_root_id')->filter()->all())->toBe([]);
});

test('group DM needs a mention', function () {
    $dm = dmWith($this->alice, $this->general->user, Channel::KIND_GROUP_DM);
    $dm->addMember($this->owner);

    say($this->alice, $dm, 'just chatting');
    expect(AgentRequest::count())->toBe(0);

    say($this->alice, $dm, 'what do you think @General?');
    expect(requestsFor($this->general)->count())->toBe(1);
});

test('thread mention keeps the thread root', function () {
    $channel = publicChannel($this->alice);
    $root = say($this->alice, $channel, 'a topic');
    expect(AgentRequest::count())->toBe(0);

    say($this->alice, $channel, '@General opinion?', $root->id);

    expect(requestsFor($this->general)->sole()->thread_root_id)->toBe($root->id);
});

test('Claudette ignores everyone but her owner', function () {
    $channel = publicChannel($this->alice);
    $before = Message::count();

    say($this->alice, $channel, '@Claudette hello');
    expect(AgentRequest::count())->toBe(0)
        ->and(Message::count())->toBe($before + 1)
        ->and($channel->hasMember($this->claudette->user))->toBeFalse();
    $channel->addMember($this->owner);

    say($this->owner, $channel, '@Claudette hello');
    expect(requestsFor($this->claudette)->sole()->status)->toBe(AgentRequest::PENDING);
});

test('agents never trigger agents', function () {
    $channel = publicChannel($this->alice);
    $channel->addMember($this->general->user);
    $channel->addMember($this->claudette->user);

    app(MessagePoster::class)->post($this->general->user, $channel, 'ask @Claudette and @General', null, (string) Str::uuid());

    expect(AgentRequest::count())->toBe(0);
});

test('an edit adding a mention queues nothing', function () {
    $channel = publicChannel($this->alice);
    $message = say($this->alice, $channel, 'plain');

    asUser($this->alice)->patchJson("/api/v1/messages/{$message->id}", ['body' => 'now @General'])->assertOk();

    expect(AgentRequest::count())->toBe(0);
});

test('21st request of the day is refused with the limit note in the requester\'s language', function () {
    $this->alice->forceFill(['locale' => 'fr'])->save();
    $channel = publicChannel($this->alice);
    for ($i = 1; $i <= 20; $i++) {
        say($this->alice, $channel, "@General question $i");
    }
    expect(requestsFor($this->general)->where('status', AgentRequest::PENDING)->count())->toBe(20);

    $message = say($this->alice, $channel, '@General question 21');

    $request = requestsFor($this->general)->where('message_id', $message->id)->sole();
    expect($request->status)->toBe(AgentRequest::REFUSED)->and($request->error)->toBe('limit');
    $note = Message::where('parent_id', $message->id)->where('user_id', $this->general->user_id)->sole();
    expect($note->body)->toBe('Tu as utilisé tes questions du jour à General Claude. Réessaie demain.');

    // Someone else is not affected by Alice's limit.
    $bob = User::factory()->create();
    $channel->addMember($bob);
    say($bob, $channel, '@General me too');
    expect(requestsFor($this->general)->where('requester_id', $bob->id)->sole()->status)->toBe(AgentRequest::PENDING);
});

test('the day starts at midnight in Jerusalem', function () {
    $channel = publicChannel($this->alice);
    // 00:30 in Jerusalem is still the evening before in UTC; 23:30 the night before is the same UTC day.
    $this->travelTo(Carbon::parse('2026-06-10 00:30', 'Asia/Jerusalem'));
    $before = Carbon::parse('2026-06-09 23:30', 'Asia/Jerusalem')->utc();
    foreach (range(1, 20) as $i) {
        $old = Message::factory()->create(['channel_id' => $channel->id, 'user_id' => $this->alice->id]);
        AgentRequest::insert([[
            'agent_user_id' => $this->general->user_id, 'message_id' => $old->id, 'channel_id' => $channel->id,
            'requester_id' => $this->alice->id, 'status' => AgentRequest::DONE,
            'created_at' => $before, 'updated_at' => $before,
        ]]);
    }

    $message = say($this->alice, $channel, '@General a fresh day');

    expect(requestsFor($this->general)->where('message_id', $message->id)->sole()->status)->toBe(AgentRequest::PENDING);
});

test('200 in all refuses others but not the owner', function () {
    $channel = publicChannel($this->alice);
    $channel->addMember($this->owner);
    $rows = [];
    for ($i = 0; $i < 200; $i++) {
        $other = Message::factory()->create(['channel_id' => $channel->id, 'user_id' => $this->alice->id]);
        $rows[] = [
            'agent_user_id' => $this->general->user_id, 'message_id' => $other->id, 'channel_id' => $channel->id,
            'requester_id' => User::factory()->create()->id, 'status' => AgentRequest::DONE,
            'created_at' => now(), 'updated_at' => now(),
        ];
    }
    AgentRequest::insert($rows);

    $refused = say($this->alice, $channel, '@General one too many');
    $allowed = say($this->owner, $channel, '@General owner here');

    expect(requestsFor($this->general)->where('message_id', $refused->id)->sole()->error)->toBe('limit')
        ->and(requestsFor($this->general)->where('message_id', $allowed->id)->sole()->status)->toBe(AgentRequest::PENDING);
});

test('the owner is counted but never refused by the per-person limit', function () {
    $channel = publicChannel($this->owner);
    for ($i = 1; $i <= 21; $i++) {
        say($this->owner, $channel, "@General question $i");
    }

    expect(requestsFor($this->general)->where('status', AgentRequest::PENDING)->count())->toBe(21);
});

test('a disabled agent posts the off note once per thread per day', function () {
    $this->general->update(['enabled' => false]);
    $channel = publicChannel($this->alice);

    $first = say($this->alice, $channel, '@General are you there?');
    $second = say($this->alice, $channel, '@General hello?');
    $reply = say($this->alice, $channel, '@General again?', $first->id);

    $statuses = requestsFor($this->general)->get();
    expect($statuses->pluck('status')->unique()->all())->toBe([AgentRequest::REFUSED])
        ->and($statuses->pluck('error')->unique()->all())->toBe(['off']);
    $notes = Message::where('user_id', $this->general->user_id)->orderBy('id')->get();
    expect($notes->pluck('parent_id')->all())->toBe([$first->id, $second->id])
        ->and($notes[0]->body)->toBe('General Claude is off for now.');
});

test('the off note is once per one-to-one DM per day', function () {
    $this->general->update(['enabled' => false]);
    $dm = dmWith($this->alice, $this->general->user);

    say($this->alice, $dm, 'hello');
    say($this->alice, $dm, 'hello?');

    expect(Message::where('user_id', $this->general->user_id)->count())->toBe(1);
});

test('the demo reset deletes agent replies with the visitor\'s thread', function () {
    config(['slax.demo.reset_enabled' => true]);
    $visitor = User::factory()->demo()->create();
    $channel = publicChannel($visitor, 'visitor-room');
    $message = say($visitor, $channel, '@General hi');
    app(MessagePoster::class)->post($this->general->user, $channel, 'hello visitor', $message->id, (string) Str::uuid());
    expect(AgentRequest::count())->toBe(1);

    $this->artisan('slax:demo-reset')->assertSuccessful();

    expect(Message::where('channel_id', $channel->id)->count())->toBe(0)
        ->and(AgentRequest::count())->toBe(0);
});

test('one agent failing does not drop the other', function () {
    $this->general->update(['enabled' => false]);
    app()->bind(AgentNotes::class, fn () => new class extends AgentNotes
    {
        public function __construct() {}

        public function post(Agent $agent, AgentRequest $request, string $key): void
        {
            throw new RuntimeException('note failed');
        }
    });
    $channel = publicChannel($this->owner);

    $message = say($this->owner, $channel, '@General and @Claudette please');

    expect(requestsFor($this->general)->where('message_id', $message->id)->sole()->status)->toBe(AgentRequest::REFUSED)
        ->and(requestsFor($this->claudette)->where('message_id', $message->id)->sole()->status)->toBe(AgentRequest::PENDING);
});

test('the owner\'s request counts toward the 200 and others are then refused', function () {
    $channel = publicChannel($this->alice);
    $rows = [];
    foreach (range(1, 200) as $i) {
        $old = Message::factory()->create(['channel_id' => $channel->id, 'user_id' => $this->alice->id]);
        $rows[] = [
            'agent_user_id' => $this->general->user_id, 'message_id' => $old->id, 'channel_id' => $channel->id,
            'requester_id' => $i === 200 ? $this->owner->id : User::factory()->create()->id,
            'status' => AgentRequest::DONE, 'created_at' => now(), 'updated_at' => now(),
        ];
    }
    AgentRequest::insert($rows);

    $message = say($this->alice, $channel, '@General one more');

    $request = requestsFor($this->general)->where('message_id', $message->id)->sole();
    expect($request->error)->toBe('limit')
        ->and(Message::where('parent_id', $message->id)->where('user_id', $this->general->user_id)->sole()->body)
        ->toBe('You have used today\'s questions to General Claude. Try again tomorrow.');
});

test('a banned agent is refused like a disabled one, not queued', function () {
    $this->general->user->forceFill(['banned_at' => now()])->save();
    $channel = publicChannel($this->alice);

    $message = say($this->alice, $channel, '@General anyone?');

    $request = requestsFor($this->general)->where('message_id', $message->id)->sole();
    expect($request->status)->toBe(AgentRequest::REFUSED)->and($request->error)->toBe('off');
    expect(Message::where('parent_id', $message->id)->where('user_id', $this->general->user_id)->sole()->body)
        ->toBe('General Claude is off for now.');
});

test('the limit note is posted once per requester per day', function () {
    $channel = publicChannel($this->alice);
    for ($i = 1; $i <= 20; $i++) {
        say($this->alice, $channel, "@General question $i");
    }
    $first = say($this->alice, $channel, '@General question 21');
    $second = say($this->alice, $channel, '@General question 22');

    expect(requestsFor($this->general)->where('message_id', $second->id)->sole()->status)->toBe(AgentRequest::REFUSED)
        ->and(Message::where('user_id', $this->general->user_id)->pluck('parent_id')->all())->toBe([$first->id]);

    // Someone else gets their own note; the next day Alice gets hers again.
    $bob = User::factory()->create();
    $channel->addMember($bob);
    foreach (range(1, 20) as $i) {
        say($bob, $channel, "@General bob $i");
    }
    $bobRefused = say($bob, $channel, '@General bob 21');
    expect(Message::where('parent_id', $bobRefused->id)->where('user_id', $this->general->user_id)->count())->toBe(1);

    $this->travel(1)->day();
    foreach (range(1, 20) as $i) {
        say($this->alice, $channel, "@General later $i");
    }
    $later = say($this->alice, $channel, '@General later 21');
    expect(Message::where('parent_id', $later->id)->where('user_id', $this->general->user_id)->count())->toBe(1);
});

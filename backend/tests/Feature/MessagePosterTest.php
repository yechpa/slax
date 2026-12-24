<?php

use App\Events\MessageCreated;
use App\Models\Message;
use App\Models\User;
use App\Services\MessagePoster;
use Database\Seeders\DefaultWorkspaceSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DefaultWorkspaceSeeder::class);
});

test('posts a reply as the given author and broadcasts it', function () {
    Event::fake([MessageCreated::class]);
    $owner = User::factory()->create();
    $author = User::factory()->create();
    $channel = publicChannel($owner);
    $channel->members()->attach($author);
    $parent = Message::factory()->create(['channel_id' => $channel->id, 'user_id' => $owner->id]);

    $message = app(MessagePoster::class)->post($author, $channel, 'a reply', $parent->id, (string) Str::uuid());

    expect($message)->toBeInstanceOf(Message::class)
        ->and($message->user_id)->toBe($author->id)
        ->and($message->parent_id)->toBe($parent->id)
        ->and($message->body)->toBe('a reply');
    Event::assertDispatchedTimes(MessageCreated::class, 1);
});

test('same client_id twice returns null the second time', function () {
    Event::fake([MessageCreated::class]);
    $author = User::factory()->create();
    $channel = publicChannel($author);
    $clientId = (string) Str::uuid();
    $poster = app(MessagePoster::class);

    expect($poster->post($author, $channel, 'once', null, $clientId))->toBeInstanceOf(Message::class)
        ->and($poster->post($author, $channel, 'once', null, $clientId))->toBeNull();
    expect(Message::where('client_id', $clientId)->count())->toBe(1);
    Event::assertDispatchedTimes(MessageCreated::class, 1);
});

test('refuses an author who may not post even when another user is signed in', function () {
    $member = User::factory()->create();
    $outsider = User::factory()->create();
    $channel = privateChannel($member);

    $this->actingAs($member);

    expect(fn () => app(MessagePoster::class)->post($outsider, $channel, 'hello', null, (string) Str::uuid()))
        ->toThrow(AuthorizationException::class);
    expect(Message::count())->toBe(0);
});

<?php

use App\Contracts\IdentityProvider;
use App\Events\UserRegistered;
use App\Models\User;
use App\Services\Identity\GoogleProfile;
use App\Services\Identity\IdentityProviderException;
use App\Services\Turnstile;
use App\Services\UserSessions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeIdentityProvider;
use Tests\TestCase;

/**
 * The SPA calls the API from its own origin, which Sanctum treats as "stateful"
 * (session cookie). Requests without that origin get no session at all.
 */
function spa(): TestCase
{
    return test()->withHeaders(['Referer' => 'http://localhost/']);
}

// The application binds the real Google provider in tests too (see IdentityBindingTest): fake it here.
beforeEach(fn () => app()->instance(IdentityProvider::class, new FakeIdentityProvider));

function identity(): FakeIdentityProvider
{
    $provider = app(IdentityProvider::class);
    assert($provider instanceof FakeIdentityProvider);

    return $provider;
}

function googleProfile(array $overrides = []): GoogleProfile
{
    return new GoogleProfile(...array_merge([
        'sub' => 'google-sub-1',
        'email' => 'Alice@Example.com',
        'emailVerified' => true,
        'name' => 'Alice',
        'avatar' => 'https://lh3.example.test/alice.png',
    ], $overrides));
}

/** Runs `start` and returns what was stored in the session ({state, nonce}). */
function startLogin(): array
{
    spa()->postJson('/api/v1/auth/google/start', ['turnstile_token' => 'ok'])->assertOk();

    return session('google_oauth');
}

function callback(array $oauth, array $query = []): TestResponse
{
    return test()->withSession(['google_oauth' => $oauth])
        ->getJson('/auth/google/callback?'.http_build_query(array_merge(
            ['code' => 'auth-code', 'state' => $oauth['state']],
            $query,
        )));
}

test('start_rejects_bad_turnstile_token', function () {
    app(Turnstile::class)->passes = false;

    spa()->postJson('/api/v1/auth/google/start', ['turnstile_token' => 'bad'])
        ->assertUnprocessable()
        ->assertExactJson(['error' => 'turnstile_failed']);

    expect(session('google_oauth'))->toBeNull();

    spa()->postJson('/api/v1/auth/google/start', [])->assertUnprocessable()->assertJsonValidationErrors('turnstile_token');
});

test('start returns a google url carrying the state and nonce kept in session', function () {
    $response = spa()->postJson('/api/v1/auth/google/start', ['turnstile_token' => 'ok'])->assertOk();

    $oauth = session('google_oauth');
    parse_str(parse_url($response->json('redirect_url'), PHP_URL_QUERY), $query);

    expect($oauth['state'])->toHaveLength(40)
        ->and($oauth['nonce'])->toHaveLength(40)
        ->and($oauth['state'])->not->toBe($oauth['nonce'])
        ->and($query['state'])->toBe($oauth['state'])
        ->and($query['nonce'])->toBe($oauth['nonce']);
});

test('callback_rejects_wrong_state', function () {
    $oauth = startLogin();

    callback($oauth, ['state' => 'forged'])->assertRedirect('/?auth_error=invalid_state');

    test()->getJson('/auth/google/callback?code=x&state=anything')->assertRedirect('/?auth_error=invalid_state');

    expect(User::count())->toBe(0);
});

test('callback_rejects_wrong_nonce', function () {
    $oauth = startLogin();
    identity()->expectNonce('a-nonce-the-provider-did-not-sign');

    callback($oauth)->assertRedirect('/?auth_error=invalid_token');

    expect(User::count())->toBe(0);
});

test('callback hands the session nonce and the code to the identity provider', function () {
    $oauth = startLogin();
    identity()->returns(googleProfile())->expectNonce($oauth['nonce']);

    callback($oauth, ['code' => 'the-code'])->assertRedirect('/');

    expect(identity()->receivedNonce)->toBe($oauth['nonce'])
        ->and(identity()->receivedCode)->toBe('the-code');
});

test('callback fails closed when the provider throws', function () {
    $oauth = startLogin();
    identity()->throws(new IdentityProviderException('boom'));

    callback($oauth)->assertRedirect('/?auth_error=invalid_token');
    test()->assertGuest('web');
});

test('callback_failures_redirect_to_the_spa_with_a_stable_code', function () {
    // Google sends the user back with ?error=… (consent refused) and no code.
    $oauth = startLogin();
    callback($oauth, ['code' => null, 'error' => 'access_denied'])->assertRedirect('/?auth_error=provider_error');
    test()->assertGuest('web');

    $oauth = startLogin();
    callback($oauth, ['code' => ''])->assertRedirect('/?auth_error=provider_error');

    // A plain browser navigation (Accept: text/html) gets the same redirect, never JSON.
    $oauth = startLogin();
    test()->withSession(['google_oauth' => $oauth])
        ->get('/auth/google/callback?'.http_build_query(['code' => 'c', 'state' => 'forged']))
        ->assertRedirect('/?auth_error=invalid_state');

    expect(User::count())->toBe(0);
});

test('callback state and nonce are single use', function () {
    $oauth = startLogin();
    identity()->returns(googleProfile());

    callback($oauth)->assertRedirect('/');
    expect(session('google_oauth'))->toBeNull();

    test()->flushSession();
    test()->getJson('/auth/google/callback?'.http_build_query(['code' => 'c', 'state' => $oauth['state']]))
        ->assertRedirect('/?auth_error=invalid_state');
});

test('unverified_google_email_refused', function () {
    $oauth = startLogin();
    identity()->returns(googleProfile(['emailVerified' => false]));

    callback($oauth)->assertRedirect('/?auth_error=email_unverified');

    expect(User::count())->toBe(0);
    test()->assertGuest('web');
});

test('first_login_creates_user_and_second_reuses_by_google_sub', function () {
    Event::fake([UserRegistered::class]);
    identity()->returns(googleProfile());

    callback(startLogin())->assertRedirect('/');

    $user = User::sole();
    expect($user->google_sub)->toBe('google-sub-1')
        ->and($user->email)->toBe('alice@example.com')
        ->and($user->name)->toBe('Alice')
        ->and($user->avatar_url)->toBe('https://lh3.example.test/alice.png')
        ->and($user->locale)->toBe('en')
        ->and($user->theme)->toBe('console')
        ->and($user->is_admin)->toBeFalse()
        ->and($user->banned_at)->toBeNull();
    test()->assertAuthenticatedAs($user, 'web');
    Event::assertDispatchedTimes(UserRegistered::class, 1);
    Event::assertDispatched(UserRegistered::class, fn ($e) => $e->user->is($user));

    test()->flushSession();
    app('auth')->forgetGuards();
    identity()->returns(googleProfile(['name' => 'Alice B.']));

    callback(startLogin())->assertRedirect('/');

    expect(User::count())->toBe(1)
        ->and($user->fresh()->name)->toBe('Alice B.');
    Event::assertDispatchedTimes(UserRegistered::class, 1);
});

test('admin_flag_only_for_admin_emails', function () {
    config(['slax.admin_emails' => ['boss@example.com']]);

    identity()->returns(googleProfile(['sub' => 'sub-boss', 'email' => 'Boss@Example.com']));
    callback(startLogin())->assertRedirect('/');

    identity()->returns(googleProfile(['sub' => 'sub-other', 'email' => 'other@example.com']));
    callback(startLogin())->assertRedirect('/');

    expect(User::where('google_sub', 'sub-boss')->sole()->is_admin)->toBeTrue()
        ->and(User::where('google_sub', 'sub-other')->sole()->is_admin)->toBeFalse();
});

test('banned_user_cannot_login', function () {
    User::factory()->create(['google_sub' => 'google-sub-1', 'banned_at' => now()]);
    identity()->returns(googleProfile());

    callback(startLogin())->assertRedirect('/?auth_error=banned');

    test()->assertGuest('web');
});

test('banned user with a live session is cut off', function () {
    $user = User::factory()->create(['banned_at' => now()]);

    spa()->actingAs($user)->getJson('/api/v1/me')
        ->assertForbidden()
        ->assertExactJson(['error' => 'account_banned']);
});

test('start_is_rate_limited_10_per_minute_per_ip', function () {
    foreach (range(1, 10) as $_) {
        spa()->postJson('/api/v1/auth/google/start', ['turnstile_token' => 'ok'])->assertOk();
    }

    spa()->postJson('/api/v1/auth/google/start', ['turnstile_token' => 'ok'])->assertTooManyRequests();
    spa()->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
        ->postJson('/api/v1/auth/google/start', ['turnstile_token' => 'ok'])->assertOk();
});

test('callback is rate limited per ip', function () {
    foreach (range(1, 20) as $_) {
        test()->getJson('/auth/google/callback?code=x&state=y')->assertRedirect('/?auth_error=invalid_state');
    }

    // A browser navigation: the SPA explains it, never a raw error page.
    test()->get('/auth/google/callback?code=x&state=y')->assertRedirect('/?auth_error=rate_limited');
});

test('me requires a session', function () {
    spa()->getJson('/api/v1/me')->assertUnauthorized();
});

test('me returns the current user without secrets', function () {
    $user = User::factory()->create(['name' => 'Alice', 'email' => 'alice@example.com']);

    spa()->actingAs($user)->getJson('/api/v1/me')
        ->assertOk()
        ->assertExactJson([
            'id' => $user->id,
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'avatar_url' => $user->avatar_url,
            'locale' => 'en',
            'theme' => 'console',
            'is_admin' => false,
            // No workspace in this test (UserDirectoryTest checks the seeded one).
            'workspace_id' => null,
        ]);
});

test('patch me updates locale and theme', function () {
    $user = User::factory()->create();

    spa()->actingAs($user)->patchJson('/api/v1/me', ['locale' => 'he', 'theme' => 'listing'])
        ->assertOk()->assertJson(['locale' => 'he', 'theme' => 'listing']);

    expect($user->fresh())->locale->toBe('he')->theme->toBe('listing');
});

test('every theme of the app can be saved to the account, the database included', function (string $theme) {
    $user = User::factory()->create();

    spa()->actingAs($user)->patchJson('/api/v1/me', ['theme' => $theme])->assertOk()->assertJson(['theme' => $theme]);

    expect($user->fresh()->theme)->toBe($theme);
})->with(['console', 'listing', 'tricolore', 'tekhelet', 'reggae']);

test('patch_me_rejects_unknown_locale', function () {
    $user = User::factory()->create();

    spa()->actingAs($user)->patchJson('/api/v1/me', ['locale' => 'de'])
        ->assertUnprocessable()->assertJsonValidationErrors('locale');
    spa()->actingAs($user)->patchJson('/api/v1/me', ['theme' => 'neon'])
        ->assertUnprocessable()->assertJsonValidationErrors('theme');
    spa()->actingAs($user)->patchJson('/api/v1/me', ['is_admin' => true, 'email' => 'x@y.z'])->assertOk();

    expect($user->fresh())->locale->toBe('en')->is_admin->toBeFalse();
});

test('logout ends the session', function () {
    $user = User::factory()->create();

    spa()->actingAs($user)->postJson('/api/v1/auth/logout')->assertNoContent();

    test()->assertGuest('web');
});

test('a request still in flight during sign-out cannot bring the session back', function () {
    // phpunit.xml points Redis at database 15; never flush anything else.
    expect((int) config('database.redis.default.database'))->toBe(15);
    Redis::connection()->flushdb();
    $user = User::factory()->create();
    $store = app('session')->driver();
    $id = Str::random(40);
    // The signed-in session, as the session store holds it.
    $signedIn = function () use ($store, $id, $user) {
        $store->setId($id);
        $store->start();
        $store->put(Auth::guard('web')->getName(), $user->id);
        $store->save();
    };
    $call = function (string $method, string $uri) use ($id) {
        app('auth')->forgetGuards();

        // withCredentials: JSON calls send cookies only when asked to.
        return spa()->withCredentials()->withCookie(config('session.cookie'), $id)->json($method, $uri);
    };
    $signedIn();
    $call('GET', '/api/v1/me')->assertOk();

    $call('POST', '/api/v1/auth/logout')->assertNoContent();
    $call('GET', '/api/v1/me')->assertUnauthorized();

    // A presence poll that read the session before the logout writes it back after (Laravel saves
    // the session at the end of every request): the ended session stays ended.
    $signedIn();
    $call('GET', '/api/v1/me')->assertUnauthorized();
    $call('POST', '/api/v1/presence/heartbeat')->assertUnauthorized();
});

/*
 * Session lifetime: 14 days, rolling (SESSION_LIFETIME, the chart's session.lifetimeMinutes),
 * so a tapped notification after a quiet week does not land on the sign-in screen. Sign-out and
 * a ban end a session at once, whatever the lifetime.
 */
test('a session lasts 14 days by default, and every answer starts the count again (rolling)', function () {
    expect(config('session.lifetime'))->toBe(20160)
        ->and((bool) config('session.expire_on_close'))->toBeFalse();
    $user = User::factory()->create();

    $this->travelTo(now()->startOfSecond());
    $first = spa()->actingAs($user)->getJson('/api/v1/me')->assertOk()->getCookie(config('session.cookie'), false);
    expect($first->getExpiresTime())->toBe(now()->addMinutes(20160)->getTimestamp());

    $this->travel(3)->days();
    $later = spa()->actingAs($user)->getJson('/api/v1/me')->assertOk()->getCookie(config('session.cookie'), false);
    expect($later->getExpiresTime())->toBe(now()->addMinutes(20160)->getTimestamp());
});

test('an ended session is remembered exactly as long as a session can live (the configured lifetime)', function () {
    expect((int) config('database.redis.default.database'))->toBe(15);
    Redis::connection()->flushdb();
    $sessions = app(UserSessions::class);

    foreach ([20160 => 'fourteen-days', 30 => 'half-an-hour'] as $minutes => $id) {
        config(['session.lifetime' => $minutes]);
        $sessions->end($id);
        expect(Redis::connection()->ttl('session-ended:'.hash('sha256', $id)))->toBe($minutes * 60)
            ->and($sessions->ended($id))->toBeTrue();
    }

    // Through the logout itself, with the default lifetime.
    config(['session.lifetime' => 20160]);
    $user = User::factory()->create();
    spa()->actingAs($user)->postJson('/api/v1/auth/logout')->assertNoContent();
    $keys = Redis::connection()->keys('*session-ended:*');
    expect($keys)->toHaveCount(3);
    $ttls = collect($keys)->map(fn (string $key) => Redis::connection()->ttl(Str::after($key, config('database.redis.options.prefix'))));
    expect($ttls->filter(fn (int $ttl) => $ttl === 20160 * 60)->count())->toBe(2);
});

test('a ban ends every session of the account the way a sign-out does: a late write cannot bring one back', function () {
    expect((int) config('database.redis.default.database'))->toBe(15);
    Redis::connection()->flushdb();
    fakeTerminations();
    $user = User::factory()->create();
    $sessions = app(UserSessions::class);
    $handler = app('session')->driver()->getHandler();
    foreach (['phone-session', 'laptop-session'] as $id) {
        $handler->write($id, serialize(['login_web_x' => $user->id]));
        $sessions->remember($user, $id);
    }

    expect($sessions->destroyAll($user))->toBe(2)
        ->and($sessions->ended('phone-session'))->toBeTrue()
        ->and($sessions->ended('laptop-session'))->toBeTrue()
        ->and(Redis::connection()->ttl('session-ended:'.hash('sha256', 'phone-session')))->toBe(20160 * 60);
});

<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Channel;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The people directory, for picking someone (a new conversation, a member to add).
 * Only what everybody in the workspace already sees next to a message: id, name, avatar.
 * Never the e-mail address, and never banned accounts.
 */
class UserController extends Controller
{
    public const MAX_RESULTS = 20;

    public const MAX_QUERY = 50;

    /**
     * GET /users?q=&limit=&not_in_channel=: non-banned users (not the caller) whose name contains
     * `q`, case-insensitively. `not_in_channel` leaves out the members of that channel (adding
     * people to it), whatever their number; a channel the caller may not see is a 404, like
     * one that does not exist.
     */
    public function index(Request $request): JsonResponse
    {
        if (is_string($q = $request->query('q'))) {
            $request->merge(['q' => trim($q)]);
        }
        $data = $request->validate([
            'q' => ['required', 'string', 'min:1', 'max:'.self::MAX_QUERY],
            'limit' => ['sometimes', 'integer', 'between:1,'.self::MAX_RESULTS],
            'not_in_channel' => ['sometimes', 'integer', 'min:1'],
        ]);

        $channel = null;
        if (isset($data['not_in_channel'])) {
            $channel = Channel::findOrFail((int) $data['not_in_channel']);
            Gate::authorize('view', $channel);
        }

        // LIKE wildcards in the query are literal characters.
        $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $data['q']).'%';

        $users = User::query()
            ->whereNull('banned_at')
            ->whereKeyNot($request->user()->id)
            ->whereKeyNot(Agent::userIdsHiddenFrom($request->user()))
            ->when($channel, fn ($users) => $users->whereDoesntHave('channels', fn ($channels) => $channels->whereKey($channel->id)))
            ->whereRaw("name ILIKE ? ESCAPE '\\'", [$pattern])
            // Case-insensitive, whatever the database collation: "amy" before "Bob".
            ->orderByRaw('lower(name)')
            ->orderBy('name')
            ->orderBy('id')
            ->limit((int) ($data['limit'] ?? self::MAX_RESULTS))
            ->get(['id', 'name', 'avatar_url', 'account_type']);

        return response()->json($users->map(fn (User $user) => self::summary($user)));
    }

    /**
     * GET /agents: the agents the caller may mention, switched off or not (one that is off
     * says so), by name. For the mention menu of a public channel, where an agent becomes a
     * member at its first mention and so is not yet among the members.
     */
    public function agents(Request $request): JsonResponse
    {
        $agents = User::query()
            ->whereIn('id', Agent::query()->select('user_id'))
            ->whereKeyNot(Agent::userIdsHiddenFrom($request->user()))
            ->orderByRaw('lower(name)')
            ->orderBy('id')
            ->get(['id', 'name', 'avatar_url', 'account_type']);

        return response()->json($agents->map(fn (User $user) => self::summary($user)));
    }

    /** @return array{id: int, name: string, avatar_url: string|null, is_agent: bool} */
    private static function summary(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'avatar_url' => $user->avatar_url,
            'is_agent' => $user->isAgent(),
        ];
    }
}

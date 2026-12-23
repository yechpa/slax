<?php

namespace App\Console\Commands;

use App\Models\Agent;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Creates or updates the two agent members. Idempotent. Never dispatches UserRegistered (no channel joins). */
class AgentsInstall extends Command
{
    protected $signature = 'slax:agents:install';

    protected $description = 'Create or update the agent members (General Claude, Claudette)';

    private const AGENTS = [
        Agent::GENERAL => ['name' => 'General Claude', 'context' => 20],
        Agent::CLAUDETTE => ['name' => 'Claudette', 'context' => 50],
    ];

    public function handle(): int
    {
        // General Claude needs nobody; Claudette needs her owner, and is skipped (with a warning) without one.
        $owner = $this->owner();

        DB::transaction(function () use ($owner) {
            foreach (self::AGENTS as $slug => $spec) {
                if ($slug === Agent::CLAUDETTE && $owner === null) {
                    continue;
                }
                $existing = Agent::bySlug($slug);
                $user = $existing?->user ?? new User;
                $user->fill([
                    'email' => "{$slug}@agents.slax.invalid",
                    'name' => $spec['name'],
                    'avatar_url' => "/agents/{$slug}.svg",
                ]);
                $user->forceFill(['account_type' => User::ACCOUNT_AGENT, 'google_sub' => null])->save();

                Agent::updateOrCreate(['user_id' => $user->id], [
                    'slug' => $slug,
                    'owner_user_id' => $slug === Agent::CLAUDETTE ? $owner->id : null,
                    'context_messages' => $spec['context'],
                ]);
            }
        });

        $this->info($owner === null ? 'Agents installed: General Claude.' : 'Agents installed: General Claude, Claudette.');

        return self::SUCCESS;
    }

    /** Claudette's owner, or null after a warning saying why she is skipped. */
    private function owner(): ?User
    {
        $email = trim((string) config('slax.agents.claudette_owner_email'));
        if ($email === '') {
            $this->warn('Claudette skipped: SLAX_CLAUDETTE_OWNER_EMAIL is not set (Claudette needs an owner).');

            return null;
        }
        $owner = User::whereRaw('lower(email) = ?', [strtolower($email)])->where('account_type', '!=', User::ACCOUNT_AGENT)->first();
        if ($owner === null) {
            $this->warn("Claudette skipped: no user has the e-mail {$email} (the owner must sign in once first).");
        }

        return $owner;
    }
}

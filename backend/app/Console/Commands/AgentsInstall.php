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
        $email = trim((string) config('slax.agents.claudette_owner_email'));
        if ($email === '') {
            $this->error('SLAX_CLAUDETTE_OWNER_EMAIL is not set: Claudette needs an owner.');

            return self::FAILURE;
        }
        $owner = User::whereRaw('lower(email) = ?', [strtolower($email)])->where('account_type', '!=', User::ACCOUNT_AGENT)->first();
        if ($owner === null) {
            $this->error("No user has the e-mail {$email}: the owner must sign in once first.");

            return self::FAILURE;
        }

        DB::transaction(function () use ($owner) {
            foreach (self::AGENTS as $slug => $spec) {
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

        $this->info('Agents installed: General Claude, Claudette.');

        return self::SUCCESS;
    }
}

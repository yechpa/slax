<?php

namespace App\Console\Commands;

use App\Models\Agent;
use Illuminate\Console\Command;

/** Issues an agent's worker token, once, to the terminal. The previous one stops working. */
class AgentsToken extends Command
{
    protected $signature = 'slax:agents:token {slug : general or claudette}';

    protected $description = 'Issue the API token of an agent (printed once; the old one is revoked)';

    public function handle(): int
    {
        $agent = Agent::bySlug((string) $this->argument('slug'));
        if ($agent === null) {
            $this->error('Unknown agent (run slax:agents:install first).');

            return self::FAILURE;
        }

        $user = $agent->user;
        $user->tokens()->delete();
        $this->line($user->createToken('worker', ['agent'])->plainTextToken);

        return self::SUCCESS;
    }
}

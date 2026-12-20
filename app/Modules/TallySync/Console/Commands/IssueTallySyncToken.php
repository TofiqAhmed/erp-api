<?php

namespace App\Modules\TallySync\Console\Commands;

use App\Models\User;
use App\Modules\TallySync\Http\Middleware\EnsureTallySyncToken;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('tally-sync:issue-token')]
#[Description('Issue the sync agent its API token (replacing any earlier one). The token is shown once; it can only call the tally-sync endpoints.')]
class IssueTallySyncToken extends Command
{
    public const SERVICE_USER_EMAIL = 'tally-sync@system.local';

    private const TOKEN_NAME = 'tally-agent';

    public function handle(): int
    {
        $user = User::query()->firstOrCreate(
            ['email' => self::SERVICE_USER_EMAIL],
            ['name' => 'Tally Sync Agent', 'password' => Str::random(64), 'is_active' => true],
        );

        $user->tokens()->where('name', self::TOKEN_NAME)->delete();

        $token = $user->createToken(self::TOKEN_NAME, [EnsureTallySyncToken::ABILITY]);

        $this->info('Token for the Tally sync agent (shown once — store it in the agent config):');
        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}

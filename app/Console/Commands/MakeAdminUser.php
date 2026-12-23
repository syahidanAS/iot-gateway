<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class MakeAdminUser extends Command
{
    protected $signature = 'arz:make-admin {email : User email address} {--revoke : Remove admin privileges instead}';

    protected $description = 'Grant or revoke Admin CMS privileges for an ARZ Control user';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $user = User::where('email', $email)->first();

        if (!$user) {
            $this->error("User with email '{$email}' not found.");
            return self::FAILURE;
        }

        $revoke = (bool) $this->option('revoke');
        $user->is_admin = !$revoke;
        $user->save();

        if ($revoke) {
            $this->info("Admin privileges revoked for {$user->email}.");
        } else {
            $this->info("User {$user->email} is now an Admin.");
        }

        return self::SUCCESS;
    }
}

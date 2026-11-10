<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class MakeSuperAdmin extends Command
{
    protected $signature = 'mozia:make-super-admin
                            {email? : The email of the user to promote}
                            {--create : Create a new super admin user}
                            {--revoke : Revoke super admin from the user}';

    protected $description = 'Promote or create a super admin user who bypasses all ACL';

    public function handle(): int
    {
        if ($this->option('create')) {
            return $this->createSuperAdmin();
        }

        $email = $this->argument('email') ?? $this->ask('Enter the email of the user to promote');

        if (! $email) {
            $this->error('Email is required.');

            return self::FAILURE;
        }

        $user = User::query()->where('email', $email)->first();

        if (! $user) {
            $this->error("User with email [{$email}] not found.");

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            $user->forceFill(['is_super_admin' => false])->save();
            $this->info("Super admin revoked from {$user->name} ({$user->email}).");

            return self::SUCCESS;
        }

        if ($user->isSuperAdmin()) {
            $this->warn("{$user->name} ({$user->email}) is already a super admin.");

            return self::SUCCESS;
        }

        $user->forceFill(['is_super_admin' => true])->save();
        $this->info("✓ {$user->name} ({$user->email}) is now a super admin.");

        return self::SUCCESS;
    }

    protected function createSuperAdmin(): int
    {
        $name = $this->ask('Name');
        $email = $this->ask('Email');
        $password = $this->secret('Password');

        if (! $name || ! $email || ! $password) {
            $this->error('Name, email, and password are all required.');

            return self::FAILURE;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->error("A user with email [{$email}] already exists. Use the promote command instead.");

            return self::FAILURE;
        }

        $user = (new User)->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'is_super_admin' => true,
            'email_verified_at' => now(),
        ]);
        $user->save();

        $this->info("✓ Super admin created: {$user->name} ({$user->email})");

        return self::SUCCESS;
    }
}

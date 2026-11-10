<?php

namespace Database\Seeders;

use App\Models\User;
// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * The sample account (test@example.com, password "password") is a development
     * fixture. REL-05: it is created only in the local and testing environments; anywhere
     * else seeding creates nothing and says why, so `migrate --seed` on a server can never
     * leave a known login behind. The first real account comes from mozia:bootstrap-admin.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Skipping development fixtures: sample accounts are created only in the local and testing environments. Create the first administrator with `php artisan mozia:bootstrap-admin`.');

            return;
        }

        // User::factory(10)->create();

        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);
    }
}

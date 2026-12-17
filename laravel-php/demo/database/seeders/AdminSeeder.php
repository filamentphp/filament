<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::firstOrCreate(['email' => 'admin@example.com'], static fn (): array => [
            'name' => 'Demo Admin',
            'email_verified_at' => now(),
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        if ($user->wasRecentlyCreated) {
            return;
        }

        if (! $user->is_admin || ! $user->hasVerifiedEmail() || ! Hash::check('password', $user->getAuthPassword())) {
            throw new RuntimeException('Change the existing user’s email address before seeding admin@example.com.');
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(AdminSeeder::class);

        foreach ([
            ['Test User', 'test@example.com', 'Welcome to the journal'],
            ['Other Author', 'author@example.com', 'Notes from another author'],
        ] as [$name, $email, $title]) {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'email_verified_at' => now(),
                'password' => Hash::make(Str::random(40)),
            ]);
            Post::create(['user_id' => $user->getKey(), 'title' => $title]);
        }
    }
}

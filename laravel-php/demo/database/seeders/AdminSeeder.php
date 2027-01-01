<?php

namespace Database\Seeders;

use Acme\Billing\Models\Invoice;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Project;
use App\Models\ProjectTemplate;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = 'admin@example.com';
        $slugs = ['north', 'south'];
        $ownerIds = Organization::whereIn('slug', $slugs)->pluck('user_id');
        $hasBothWorkspaces = $ownerIds->count() === count($slugs);
        $user = User::where('email', $email)->first();

        if ($hasBothWorkspaces && ! $user) {
            $user = User::findOrFail($ownerIds->first());
        }

        if ($ownerIds->diff([$user?->id])->isNotEmpty()) {
            throw new RuntimeException('Resolve conflicting workspace ownership before seeding admin@example.com.');
        }

        if ($user) {
            $matchesDemo = $hasBothWorkspaces || ($user->hasVerifiedEmail() && Hash::check('password', $user->getAuthPassword()));

            if (! $user->is_admin || ! $matchesDemo) {
                throw new RuntimeException('Resolve the conflicting account before seeding admin@example.com.');
            }
        } else {
            $user = User::create([
                'email' => $email,
                'name' => 'Demo Admin',
                'email_verified_at' => now(),
                'password' => Hash::make('password'),
                'is_admin' => true,
            ]);
        }

        User::firstOrCreate(['email' => 'colleague@example.com'], [
            'name' => 'Demo Colleague',
            'email_verified_at' => now(),
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        foreach (['Product launch', 'Design review', 'Team retreat'] as $name) {
            ProjectTemplate::firstOrCreate(['name' => $name]);
        }

        $projects = [
            'north' => ['Website redesign' => 'Refresh the marketing site', 'Mobile app' => null, 'Customer portal' => 'Self-service billing and support', 'Data warehouse' => null, 'Brand guidelines' => 'One voice across every channel', 'Partner API' => null],
            'south' => ['Office move' => 'Relocate the team in March', 'Hiring plan' => null],
        ];

        foreach ($slugs as $slug) {
            $organization = $user->organizations()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

            foreach ($projects[$slug] as $name => $summary) {
                $project = Project::firstOrCreate(['organization_id' => $organization->getKey(), 'name' => $name], ['owner' => (string) $user->getKey()]);

                if ($name === 'Website redesign') {
                    foreach (['Review wireframes', 'Prepare launch copy', 'Schedule accessibility review'] as $position => $task) {
                        $project->tasks()->firstOrCreate(['name' => $task], ['position' => $position + 1]);
                    }

                    $project->templates()->syncWithoutDetaching(ProjectTemplate::whereIn('name', ['Design review', 'Product launch'])->pluck('id'));
                    $project->attachTags(['Marketing', 'Accessibility']);
                    $project->attachTags(['Redesign'], 'topic');
                }

                if (($summary !== null) && ! $project->brief()->exists()) {
                    $project->brief()->create(['summary' => $summary]);
                }
            }
        }

        $user->forceFill(['manages_prices' => true])->save();

        foreach ([
            ['Oak desk lamp', '89.00', 24, '2026-03-02', true],
            ['Felt desk mat', '29.50', 0, '2025-11-14', false],
            ['Walnut bookends', '45.00', 12, null, null],
        ] as [$name, $price, $stock, $publishedAt, $isFeatured]) {
            Product::firstOrCreate(['name' => $name], ['price' => $price, 'stock' => $stock])->forceFill(['published_at' => $publishedAt, 'is_featured' => $isFeatured])->save();
        }

        foreach (['Northwind Traders' => 120000, 'Contoso' => 4550] as $customer => $amount) {
            Invoice::firstOrCreate(['customer' => $customer], ['amount' => $amount, 'currency' => 'GBP']);
        }
    }
}

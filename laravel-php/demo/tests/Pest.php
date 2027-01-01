<?php

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('.');

pest()->use(DatabaseMigrations::class)->beforeEach(function (): void {
    $this->seed(AdminSeeder::class);
    $this->actingAs(User::where('email', 'admin@example.com')->sole());
})->in('BillingTest.php', 'PanelTest.php', 'SettingsTest.php', 'ProjectsTest.php', 'FileUploadsTest.php', 'ImagesTest.php');

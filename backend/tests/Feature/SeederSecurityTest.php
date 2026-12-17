<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeederSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_does_not_create_demo_accounts_by_default(): void
    {
        config(['app.demo_seed_enabled' => false, 'app.training_routes_enabled' => false]);

        $this->seed();

        $this->assertDatabaseCount('users', 0);
    }
}

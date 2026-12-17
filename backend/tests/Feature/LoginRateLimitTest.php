<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_is_limited_per_identity(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/login', ['email' => 'no-user@example.invalid', 'password' => 'not-valid'])->assertStatus(422);
        }

        $this->postJson('/api/login', ['email' => 'no-user@example.invalid', 'password' => 'not-valid'])->assertTooManyRequests();
    }
}

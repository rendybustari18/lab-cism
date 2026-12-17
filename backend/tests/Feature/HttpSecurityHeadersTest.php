<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HttpSecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_untrusted_origins_do_not_receive_cors_permission(): void
    {
        config(['cors.allowed_origins' => []]);

        $this->withHeader('Origin', 'https://untrusted.example')
            ->getJson('/api/profile')
            ->assertUnauthorized()
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }
}

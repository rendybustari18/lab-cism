<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserResourceSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_user_list_never_returns_password_hashes(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        User::factory()->create(['role' => 'requester', 'active' => true]);
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/users')->assertOk();

        foreach ($response->json('data') as $user) {
            $this->assertArrayNotHasKey('password', $user);
            $this->assertArrayNotHasKey('remember_token', $user);
        }
    }

    public function test_admin_user_update_response_never_returns_password_hashes(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $target = User::factory()->create(['role' => 'requester', 'active' => true]);
        Sanctum::actingAs($admin);

        $response = $this->putJson('/api/users/'.$target->id, ['name' => 'Updated Requester'])->assertOk();

        $this->assertArrayNotHasKey('password', $response->json());
        $this->assertArrayNotHasKey('remember_token', $response->json());
    }

    public function test_unauthenticated_profile_request_returns_json_unauthorized(): void
    {
        $this->getJson('/api/profile')->assertUnauthorized();
    }

    public function test_unauthenticated_profile_request_without_accept_header_is_unauthorized(): void
    {
        $this->get('/api/profile')->assertUnauthorized();
    }

    public function test_training_routes_are_absent_when_training_is_disabled(): void
    {
        config(['app.training_routes_enabled' => false]);
        $this->postJson('/api/sessions', ['email' => 'training@example.invalid'])->assertNotFound();
    }

    public function test_expired_bearer_tokens_are_rejected(): void
    {
        config(['sanctum.expiration' => 30]);
        $user = User::factory()->create(['role' => 'requester', 'active' => true]);
        $plainTextToken = $user->createToken('test')->plainTextToken;
        DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->update(['created_at' => now()->subMinutes(31)]);

        $this->withHeader('Authorization', 'Bearer '.$plainTextToken)
            ->getJson('/api/profile')
            ->assertUnauthorized();
    }

    public function test_changing_user_access_revokes_existing_tokens(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $target = User::factory()->create(['role' => 'requester', 'active' => true]);
        $target->createToken('test');
        Sanctum::actingAs($admin);

        $this->putJson('/api/users/'.$target->id, ['active' => false])->assertOk();

        $this->assertSame(0, $target->tokens()->count());
    }
}

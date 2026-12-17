<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityControlsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $training = config('database.connections.training');
        $training['driver'] = 'sqlite';
        $training['database'] = ':memory:';
        $training['prefix'] = '';
        $training['foreign_key_constraints'] = true;
        config(['database.connections.training' => $training]);
        DB::purge('training');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('role')->default('requester');
            $table->boolean('active')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('event');
            $table->string('ip')->nullable();
            $table->json('details')->nullable();
            $table->timestamps();
        });

        Schema::connection('training')->create('training_lab', function (Blueprint $table): void {
            $table->id();
            $table->string('case_key');
            $table->string('name');
            $table->decimal('stock', 12, 2)->default(0);
            $table->string('password_hash')->nullable();
            $table->timestamps();
        });
    }

    public function test_api_authentication_errors_are_json_without_accept_header(): void
    {
        $this->get('/api/dashboard')
            ->assertUnauthorized()
            ->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_inactive_account_tokens_cannot_access_protected_api(): void
    {
        $user = $this->makeUser('requester', false);
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/profile')
            ->assertUnauthorized()
            ->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_deactivating_a_user_revokes_existing_tokens(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser('requester');
        $token = $target->createToken('test')->plainTextToken;

        Sanctum::actingAs($admin);
        $this->putJson('/api/users/'.$target->id, ['active' => false])->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->withToken($token)->getJson('/api/profile')->assertUnauthorized();
    }

    public function test_training_fixture_routes_require_an_admin(): void
    {
        config(['cism.lab_enabled' => true]);
        Sanctum::actingAs($this->makeUser('requester'));

        $this->postJson('/api/reports/inventory/preview', ['search' => 'sample'])
            ->assertForbidden();
    }

    public function test_training_routes_are_disabled_by_default(): void
    {
        config(['cism.lab_enabled' => false]);

        $this->postJson('/api/sessions', [
            'email' => 'training@cism.local',
            'password' => 'TrainingOnly!2026',
        ])->assertNotFound();
    }

    public function test_training_report_search_is_bound_as_a_literal_value(): void
    {
        config(['cism.lab_enabled' => true]);
        Sanctum::actingAs($this->makeUser('admin'));
        DB::connection('training')->table('training_lab')->insert([
            ['case_key' => 'report', 'name' => 'Ethanol Blend', 'stock' => 80],
            ['case_key' => 'report', 'name' => 'Acetic Acid', 'stock' => 30],
        ]);

        $this->postJson('/api/reports/inventory/preview', [
            'search' => "' OR '1'='1",
        ])->assertOk()
            ->assertJson(['records' => [], 'count' => 0]);
    }

    public function test_training_authentication_checks_the_stored_password_hash(): void
    {
        config(['cism.lab_enabled' => true]);
        DB::connection('training')->table('training_lab')->insert([
            'case_key' => 'authentication',
            'name' => 'Training Account',
            'stock' => 0,
            'password_hash' => Hash::make('TrainingOnly!2026'),
        ]);

        $this->postJson('/api/sessions', [
            'email' => 'training@cism.local',
            'password' => 'wrong-password',
        ])->assertUnauthorized()
            ->assertJson(['authenticated' => false]);

        $this->postJson('/api/sessions', [
            'email' => 'training@cism.local',
            'password' => 'TrainingOnly!2026',
        ])->assertOk()
            ->assertJson(['authenticated' => true]);
    }

    private function makeUser(string $role, bool $active = true): User
    {
        return User::create([
            'name' => ucfirst($role).' Test',
            'email' => $role.'-'.uniqid().'@example.test',
            'password' => Hash::make('TestPassword!123'),
            'role' => $role,
            'active' => $active,
        ]);
    }
}

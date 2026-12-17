<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $role = 'requester'): User
    {
        return User::factory()->create(['role' => $role, 'active' => true]);
    }

    private function authenticateAs(User $user, ?\DateTimeInterface $expiresAt = null): string
    {
        $token = $user->createToken('test', ['*'], $expiresAt)->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token);

        return $token;
    }

    public function test_only_supported_routes_are_available(): void
    {
        $this->getJson('/api/profile')->assertUnauthorized();
        $this->authenticateAs($this->account('admin'));
        foreach (['sessions', 'reports/inventory/preview', 'suppliers/notes', 'requests/inspection',
            'users/access', 'documents/check', 'requests/approval', 'materials/update-stock',
            'inventory/reservations', 'audit-logs/events', 'admin/fixtures/reset'] as $route) {
            $this->assertContains($this->postJson('/api/'.$route)->status(), [404, 405], $route);
        }
    }

    public function test_users_endpoints_only_return_public_fields(): void
    {
        $this->authenticateAs($this->account('admin'));
        $target = $this->account();
        $response = $this->getJson('/api/users')->assertOk();
        foreach ($response->json('data') as $account) {
            $this->assertEqualsCanonicalizing(['id','name','email','role','active','created_at','updated_at'], array_keys($account));
        }
        $updated = $this->putJson('/api/users/'.$target->id, ['name' => 'Fixture Account'])->assertOk();
        $this->assertEqualsCanonicalizing(['id','name','email','role','active','created_at','updated_at'], array_keys($updated->json()));
        $this->authenticateAs($target);
        $this->getJson('/api/users')->assertForbidden();
    }

    public function test_login_audit_actor_and_token_revocation(): void
    {
        $password = 'Test fixture credential 2026';
        $user = $this->account();
        $user->forceFill(['password' => Hash::make($password)])->save();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/login', ['email' => $user->email, 'password' => $password])->assertOk()->json('token');
        $this->assertDatabaseHas('audit_logs', ['event' => 'login', 'user_id' => $user->id]);
        $this->assertEqualsWithDelta(1800, now()->diffInSeconds($user->tokens()->firstOrFail()->expires_at), 5);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/profile')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/profile')->assertUnauthorized();

        $oldToken = $this->authenticateAs($user);
        $this->authenticateAs($this->account('admin'));
        $this->putJson('/api/users/'.$user->id, ['active' => false])->assertOk();
        $this->assertSame(0, $user->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($oldToken)->getJson('/api/profile')->assertUnauthorized();
        $this->authenticateAs($user);
        $this->getJson('/api/profile')->assertUnauthorized();
        $this->authenticateAs($this->account(), now()->subMinute());
        $this->getJson('/api/profile')->assertUnauthorized();
    }

    public function test_inventory_approval_and_issue_update_balances_and_audit(): void
    {
        $requester = $this->account();
        $admin = $this->account('admin');
        $warehouse = $this->account('warehouse');
        $material = DB::table('materials')->insertGetId(['sku' => 'SEC-001', 'name' => 'Fixture', 'stock' => 10]);
        $this->authenticateAs($requester);
        $id = $this->postJson('/api/requests', ['material_id' => $material, 'quantity' => 4, 'purpose' => 'Fixture'])->assertOk()->json('id');
        $this->authenticateAs($this->account());
        $this->getJson('/api/requests/'.$id)->assertNotFound();
        $this->postJson('/api/requests/'.$id.'/decision', ['decision' => 'approved'])->assertForbidden();
        $this->authenticateAs($admin);
        $this->postJson('/api/requests/'.$id.'/decision', ['decision' => 'approved'])->assertOk();
        $this->assertDatabaseHas('materials', ['id' => $material, 'stock' => 10, 'reserved' => 4]);
        $this->authenticateAs($warehouse);
        $this->postJson('/api/requests/'.$id.'/issue')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/requests/'.$id.'/issue')->assertConflict();
        $this->assertDatabaseHas('materials', ['id' => $material, 'stock' => 6, 'reserved' => 0]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'request_issued', 'user_id' => $warehouse->id]);
        $this->assertDatabaseCount('movements', 1);
    }

    public function test_non_pdf_is_rejected_and_report_keeps_formula_like_text_inert(): void
    {
        $material = DB::table('materials')->insertGetId(['sku' => 'SEC-002', 'name' => '+grade']);
        $this->authenticateAs($this->account('warehouse'));
        $this->post('/api/documents', ['material_id' => $material, 'file' => UploadedFile::fake()->createWithContent('note.txt', 'Plain text')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $report = $this->get('/api/reports/inventory')->assertOk();
        $this->assertStringContainsString("'+grade", $report->streamedContent());
    }

    public function test_postgresql_rejects_invalid_reservation_at_database_boundary(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('This constraint is verified on PostgreSQL.');
        }

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('materials_stock_bounds');
        DB::transaction(fn () => DB::table('materials')->insert([
            'sku' => 'SEC-003', 'name' => 'Constraint fixture', 'stock' => 1, 'reserved' => 2,
        ]));
    }

    public function test_sds_can_be_uploaded_and_downloaded_only_by_warehouse(): void
    {
        Storage::fake('local');
        $material = DB::table('materials')->insertGetId(['sku' => 'SEC-004', 'name' => 'SDS fixture']);
        $warehouse = $this->account('warehouse');
        $this->authenticateAs($warehouse);
        $file = UploadedFile::fake()->createWithContent('fixture.pdf', "%PDF-1.4\n%%EOF\n");
        $upload = $this->post('/api/documents', ['material_id' => $material, 'file' => $file], ['Accept' => 'application/json'])->assertOk();
        $upload->assertJsonMissingPath('path');
        $id = $upload->json('id');
        $path = DB::table('documents')->where('id', $id)->value('path');
        Storage::disk('local')->assertExists($path);

        $this->authenticateAs($this->account());
        $this->getJson('/api/documents/'.$id.'/download')->assertForbidden();
        $this->authenticateAs($warehouse);
        $this->get('/api/documents/'.$id.'/download')->assertOk()->assertDownload('fixture.pdf');
        $this->app['auth']->forgetGuards();
        $this->deleteJson('/api/documents/'.$id)->assertOk();
        Storage::disk('local')->assertMissing($path);
    }
}

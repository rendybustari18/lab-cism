<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthorizationMatrixTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_and_supplier_management_are_admin_only(): void
    {
        foreach (['warehouse', 'requester'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'active' => true]));
            $this->getJson('/api/users')->assertForbidden();
            $this->getJson('/api/suppliers')->assertForbidden();
        }
    }

    public function test_sds_document_listing_is_warehouse_only(): void
    {
        foreach (['admin', 'requester'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'active' => true]));
            $this->getJson('/api/documents')->assertForbidden();
        }

        Sanctum::actingAs(User::factory()->create(['role' => 'warehouse', 'active' => true]));
        $this->getJson('/api/documents')->assertOk();
    }

    public function test_requester_cannot_view_another_requesters_request(): void
    {
        $requester = User::factory()->create(['role' => 'requester', 'active' => true]);
        $otherRequester = User::factory()->create(['role' => 'requester', 'active' => true]);
        $supplierId = DB::table('suppliers')->insertGetId(['name' => 'Fixture supplier', 'created_at' => now(), 'updated_at' => now()]);
        $materialId = DB::table('materials')->insertGetId(['sku' => 'FIX-001', 'name' => 'Fixture material', 'supplier_id' => $supplierId, 'stock' => 5, 'reserved' => 0, 'reorder_level' => 1, 'unit' => 'L', 'created_at' => now(), 'updated_at' => now()]);
        $requestId = DB::table('material_requests')->insertGetId(['user_id' => $otherRequester->id, 'material_id' => $materialId, 'quantity' => 1, 'status' => 'pending', 'purpose' => 'Fixture', 'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs($requester);

        $this->getJson('/api/requests/'.$requestId)->assertNotFound();
    }
}

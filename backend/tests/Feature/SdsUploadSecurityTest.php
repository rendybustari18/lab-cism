<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SdsUploadSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_pdf_extension_with_non_pdf_content_is_rejected(): void
    {
        Storage::fake('local');
        $warehouse = User::factory()->create(['role' => 'warehouse', 'active' => true]);
        Sanctum::actingAs($warehouse);
        $materialId = DB::table('materials')->insertGetId(['sku' => 'SDS-001', 'name' => 'Fixture', 'stock' => 1, 'reserved' => 0, 'reorder_level' => 0, 'unit' => 'L', 'created_at' => now(), 'updated_at' => now()]);

        $this->postJson('/api/documents', [
            'material_id' => $materialId,
            'file' => UploadedFile::fake()->createWithContent('fake.pdf', 'plain text, not a PDF'),
        ])->assertUnprocessable();

        $this->assertDatabaseCount('documents', 0);
    }

    public function test_pdf_signature_is_required_before_storage(): void
    {
        Storage::fake('local');
        $warehouse = User::factory()->create(['role' => 'warehouse', 'active' => true]);
        Sanctum::actingAs($warehouse);
        $materialId = DB::table('materials')->insertGetId(['sku' => 'SDS-002', 'name' => 'Fixture', 'stock' => 1, 'reserved' => 0, 'reorder_level' => 0, 'unit' => 'L', 'created_at' => now(), 'updated_at' => now()]);

        $this->postJson('/api/documents', [
            'material_id' => $materialId,
            'file' => UploadedFile::fake()->createWithContent('sample.pdf', "%PDF-1.7\nfixture\n%%EOF"),
        ])->assertOk();

        $this->assertDatabaseCount('documents', 1);
    }
}

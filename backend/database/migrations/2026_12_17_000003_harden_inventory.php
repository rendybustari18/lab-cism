<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::table('personal_access_tokens')->delete();
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('ALTER TABLE materials ADD CONSTRAINT materials_stock_bounds CHECK (stock >= 0 AND reserved >= 0 AND reserved <= stock)');
        DB::statement("ALTER TABLE material_requests ADD CONSTRAINT material_requests_valid_state CHECK (quantity > 0 AND status IN ('pending', 'approved', 'rejected', 'issued'))");
        DB::statement("ALTER TABLE movements ADD CONSTRAINT movements_valid_quantity CHECK (quantity > 0 AND type IN ('in', 'out'))");
        if (DB::selectOne("SELECT 1 FROM pg_roles WHERE rolname = 'cism_runtime'")) {
            DB::statement('REVOKE ALL ON TABLE migrations FROM cism_runtime');
            DB::statement('REVOKE UPDATE, DELETE ON TABLE audit_logs FROM cism_runtime');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('ALTER TABLE movements DROP CONSTRAINT movements_valid_quantity');
        DB::statement('ALTER TABLE material_requests DROP CONSTRAINT material_requests_valid_state');
        DB::statement('ALTER TABLE materials DROP CONSTRAINT materials_stock_bounds');
    }
};

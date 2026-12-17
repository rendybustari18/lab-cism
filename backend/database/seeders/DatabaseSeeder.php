<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Demo credentials come from the environment (DEMO_PASSWORD). There is no hard-coded default
        // in production: without it, no demo user is created.
        $password = config('cism.demo_password');
        if (! $password && ! app()->environment('production')) {
            $password = 'CismDemo!2026'; // local/testing convenience only
        }

        if ($password) {
            foreach ([['System Admin', 'admin@cism.local', 'admin'], ['Warehouse Staff', 'warehouse@cism.local', 'warehouse'], ['Requester One', 'requester1@cism.local', 'requester'], ['Requester Two', 'requester2@cism.local', 'requester']] as [$name, $email, $role]) {
                User::firstOrCreate(['email' => $email], ['name' => $name, 'password' => Hash::make($password), 'role' => $role, 'active' => true]);
            }
        } else {
            $this->command?->warn('DEMO_PASSWORD is not set: demo users were NOT created.');
        }

        $supplier = DB::table('suppliers')->where('name', 'Northstar Chemicals')->value('id') ?? DB::table('suppliers')->insertGetId(['name' => 'Northstar Chemicals', 'contact' => 'supply@northstar.local', 'notes' => 'Approved supplier', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['SOL-001', 'Ethanol 96%', 'Flammable', 120, 25], ['ACD-002', 'Acetic Acid', 'Corrosive', 45, 12], ['BUF-003', 'Buffer Solution', 'General', 8, 10], ['CLN-004', 'Sodium Hypochlorite', 'Oxidizer', 60, 15]] as [$sku, $name, $hazard, $qty, $min]) {
            if (! DB::table('materials')->where('sku', $sku)->exists()) {
                DB::table('materials')->insert(['sku' => $sku, 'name' => $name, 'hazard_class' => $hazard, 'supplier_id' => $supplier, 'stock' => $qty, 'reserved' => 0, 'reorder_level' => $min, 'unit' => 'L', 'updated_at' => now(), 'created_at' => now()]);
            }
        }

        if (config('cism.training_enabled') && $password) {
            $this->seedTrainingFixtures();
        }
    }

    private function seedTrainingFixtures(): void
    {
        $requester1 = User::where('email', 'requester1@cism.local')->value('id');
        $requester2 = User::where('email', 'requester2@cism.local')->value('id');
        $lab = DB::connection('training');
        $fixtures = [
            ['report', 'Ethanol Blend', 'Flammable stock', 80, 0, 0, '', null], ['report', 'Acetic Acid', 'Corrosive stock', 30, 0, 0, '', null], ['report', 'Buffer Sample', 'General stock', 5, 0, 0, '', null],
            ['supplier', 'Northstar Supply', 'Approved supplier dummy text', 0, 0, 0, '', $requester1], ['supplier', 'Harbor Lab Goods', 'Secondary supplier dummy text', 0, 0, 0, '', $requester2],
            ['request', 'Requester One request', 'Training sample request', 0, 0, 2, 'pending', $requester1], ['request', 'Requester Two request', 'Training sample request', 0, 0, 2, 'pending', $requester2],
            ['privilege', 'Lab Requester', 'Training user', 0, 0, 0, '', 'requester'], ['material', 'Training Solvent', 'Training stock record', 20, 0, 0, '', ''],
            ['workflow', 'Review Sample', 'Approval demo fixture', 4, 0, 6, 'pending', ''], ['race', 'Reservation Sample', 'Concurrency demo fixture', 10, 0, 0, '', ''],
            ['logging', 'Login Sample', 'Security event fixture', 0, 0, 0, '', ''], ['authentication', 'Training Account', 'Local-only lab account', 0, 0, 0, '', ''],
        ];
        foreach ($fixtures as [$case, $name, $content, $stock, $reserved, $quantity, $status, $owner]) {
            if ($lab->table('training_lab')->where('case_key', $case)->where('name', $name)->exists()) continue;
            $row = ['case_key' => $case, 'name' => $name, 'content' => $content, 'stock' => $stock, 'reserved' => $reserved, 'quantity' => $quantity, 'status' => $status, 'created_at' => now(), 'updated_at' => now()];
            if (is_int($owner)) $row['owner_id'] = $owner;
            if ($case === 'privilege') { $row['owner_id'] = $requester1; $row['role'] = 'requester'; }
            if ($case === 'authentication') $row['password_hash'] = Hash::make(config('cism.lab_password') ?: Str::random(24));
            $lab->table('training_lab')->insert($row);
        }
    }
}

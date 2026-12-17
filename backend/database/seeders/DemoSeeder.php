<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production') || ! config('app.demo_seed_enabled')) {
            throw new RuntimeException('Demo seeding is disabled in this environment.');
        }

        $password = (string) config('app.demo_seed_password');
        if (strlen($password) < 14) {
            throw new RuntimeException('Set a unique DEMO_PASSWORD with at least 14 characters.');
        }

        foreach ([['System Admin','admin@cism.local','admin'],['Warehouse Staff','warehouse@cism.local','warehouse'],['Requester One','requester1@cism.local','requester'],['Requester Two','requester2@cism.local','requester']] as [$name,$email,$role]) {
            User::firstOrCreate(['email'=>$email],['name'=>$name,'password'=>Hash::make($password),'role'=>$role,'active'=>true]);
        }

        $supplier=DB::table('suppliers')->where('name','Northstar Chemicals')->value('id') ?? DB::table('suppliers')->insertGetId(['name'=>'Northstar Chemicals','contact'=>'supply@northstar.local','notes'=>'Approved supplier','created_at'=>now(),'updated_at'=>now()]);
        foreach ([['SOL-001','Ethanol 96%','Flammable',120,25],['ACD-002','Acetic Acid','Corrosive',45,12],['BUF-003','Buffer Solution','General',8,10],['CLN-004','Sodium Hypochlorite','Oxidizer',60,15]] as [$sku,$name,$hazard,$qty,$min]) {
            if (! DB::table('materials')->where('sku',$sku)->exists()) {
                DB::table('materials')->insert(['sku'=>$sku,'name'=>$name,'hazard_class'=>$hazard,'supplier_id'=>$supplier,'stock'=>$qty,'reserved'=>0,'reorder_level'=>$min,'unit'=>'L','updated_at'=>now(),'created_at'=>now()]);
            }
        }
    }
}

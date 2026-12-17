<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class TrainingSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production') || ! config('app.training_routes_enabled')) {
            throw new RuntimeException('Training fixtures are disabled in this environment.');
        }

        $requester1=User::where('email','requester1@cism.local')->value('id');
        $requester2=User::where('email','requester2@cism.local')->value('id');
        $lab=DB::connection('training');
        $fixtures=[
            ['report','Ethanol Blend','Flammable stock',80,0,0,'',null],['report','Acetic Acid','Corrosive stock',30,0,0,'',null],['report','Buffer Sample','General stock',5,0,0,'',null],
            ['supplier','Northstar Supply','Approved supplier dummy text',0,0,0,'',$requester1],['supplier','Harbor Lab Goods','Secondary supplier dummy text',0,0,0,'',$requester2],
            ['request','Requester One request','Training sample request',0,0,2,'pending',$requester1],['request','Requester Two request','Training sample request',0,0,2,'pending',$requester2],
            ['privilege','Lab Requester','Training user',0,0,0,'','requester'],['material','Training Solvent','Training stock record',20,0,0,'',''],
            ['workflow','Review Sample','Approval demo fixture',4,0,6,'pending',''],['race','Reservation Sample','Concurrency demo fixture',10,0,0,'',''],
            ['logging','Login Sample','Security event fixture',0,0,0,'',''],['authentication','Training Account','Local-only lab account',0,0,0,'',''],
        ];

        foreach ($fixtures as [$case,$name,$content,$stock,$reserved,$quantity,$status,$owner]) {
            if ($lab->table('training_lab')->where('case_key',$case)->where('name',$name)->exists()) continue;
            $row=['case_key'=>$case,'name'=>$name,'content'=>$content,'stock'=>$stock,'reserved'=>$reserved,'quantity'=>$quantity,'status'=>$status,'created_at'=>now(),'updated_at'=>now()];
            if (is_int($owner)) $row['owner_id']=$owner;
            if ($case==='privilege') { $row['owner_id']=$requester1; $row['role']='requester'; }
            if ($case==='authentication') $row['password_hash']=Hash::make((string) config('app.demo_seed_password'));
            $lab->table('training_lab')->insert($row);
        }
    }
}

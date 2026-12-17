<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class TrainingController extends Controller
{
    private function lab(){return DB::connection('training');}
    public function run(Request $r,string $case)
    {
        if($case==='authentication') return $this->authenticate($r);
        abort_unless(auth()->check(),401);
        abort_unless(auth()->user()->role==='admin',403);
        return match($case) {
            'report'=>$this->report($r),
            'supplier'=>$this->supplier($r),
            'request'=>$this->requestDetail($r),
            'privilege'=>$this->privilege($r),
            'upload'=>$this->upload($r),
            'workflow'=>$this->workflow($r),
            'material'=>$this->material($r),
            'race'=>$this->reserve($r),
            'logging'=>$this->logging($r),
            'reset'=>$this->reset(),
            default=>abort(404),
        };
    }

    private function report(Request $r)
    {
        $d=$r->validate(['search'=>'nullable|string|max:150']); $search=$d['search']??'';
        $rows=$this->lab()->table('training_lab')->where('case_key','report')->where('name','like','%'.$search.'%')->get(['id','name','stock']);
        return ['records'=>$rows,'count'=>count($rows)];
    }

    private function supplier(Request $r)
    {
        $d=$r->validate(['content'=>'required|string|max:2000']); $row=$this->lab()->table('training_lab')->where('case_key','supplier')->orderBy('id')->first();
        $this->lab()->table('training_lab')->where('id',$row->id)->update(['content'=>$d['content'],'updated_at'=>now()]);
        return ['id'=>$row->id,'name'=>$row->name,'content'=>$d['content']];
    }

    private function requestDetail(Request $r)
    {
        $d=$r->validate(['id'=>'required|integer']); $q=$this->lab()->table('training_lab')->where('case_key','request')->where('id',$d['id']);
        $row=$q->first(); abort_unless($row,404);
        return ['id'=>$row->id,'name'=>$row->name,'content'=>$row->content,'status'=>$row->status,'owner_id'=>$row->owner_id];
    }

    private function privilege(Request $r)
    {
        $d=$r->validate(['id'=>'required|integer','role'=>['required',Rule::in(['admin','warehouse','requester'])]]);
        $row=$this->lab()->table('training_lab')->where('case_key','privilege')->where('id',$d['id'])->first(); abort_unless($row,404);
        $this->lab()->table('training_lab')->where('id',$row->id)->update(['role'=>$d['role'],'updated_at'=>now()]);
        return ['id'=>$row->id,'name'=>$row->name,'role'=>$d['role']];
    }

    private function upload(Request $r)
    {
        $d=$r->validate(['file'=>'required|file|max:10240']);
        $file=$d['file']; $path=$file->store('training-lab');
        return ['name'=>basename($file->getClientOriginalName()),'stored'=>Storage::disk('local')->exists($path),'mime'=>$file->getMimeType()];
    }

    private function authenticate(Request $r)
    {
        $d=$r->validate(['email'=>'required|email','password'=>'required|string|max:150']);
        $fixture=$this->lab()->table('training_lab')->where('case_key','authentication')->first();
        $ok=$d['email']==='training@cism.local' && $fixture && $fixture->password_hash && Hash::check($d['password'],$fixture->password_hash);
        return response()->json(['authenticated'=>(bool)$ok],$ok?200:401);
    }

    private function workflow(Request $r)
    {
        $d=$r->validate(['id'=>'required|integer']); $q=$this->lab()->table('training_lab')->where('case_key','workflow')->where('id',$d['id']);
        $row=$q->first(); abort_unless($row,404); $this->lab()->table('training_lab')->where('id',$row->id)->update(['status'=>'approved','updated_at'=>now()]); return ['status'=>'approved','reserved'=>$row->reserved];
    }

    private function material(Request $r)
    {
        $d=$r->validate(['id'=>'required|integer','name'=>'nullable|string|max:120','stock'=>'nullable|numeric|min:0','reserved'=>'nullable|numeric|min:0']);
        $row=$this->lab()->table('training_lab')->where('case_key','material')->where('id',$d['id'])->first(); abort_unless($row,404);
        $update=array_intersect_key($d,array_flip(['name','stock','reserved']));
        $this->lab()->table('training_lab')->where('id',$row->id)->update($update+['updated_at'=>now()]);
        $updated=$this->lab()->table('training_lab')->find($row->id); return ['id'=>$updated->id,'name'=>$updated->name,'stock'=>$updated->stock,'reserved'=>$updated->reserved];
    }

    private function reserve(Request $r)
    {
        $d=$r->validate(['quantity'=>'required|numeric|min:0.01|max:1000']);
        $row=$this->lab()->table('training_lab')->where('case_key','race')->first(); abort_if(!$row || $row->stock-$row->reserved<$d['quantity'],422,'Insufficient available stock'); usleep(250000); $this->lab()->table('training_lab')->where('id',$row->id)->increment('reserved',$d['quantity']); return ['reserved'=>(float)$row->reserved+(float)$d['quantity'],'stock'=>(float)$row->stock];
    }

    private function logging(Request $r)
    {
        $d=$r->validate(['event'=>'required|string|max:80']);
        return ['recorded'=>$this->lab()->table('training_audits')->where('case_key','logging')->count(),'event'=>$d['event']];
    }

    public function reset()
    {
        abort_unless(auth()->user()->role==='admin',403);
        Storage::disk('local')->deleteDirectory('training-lab');
        $this->lab()->table('training_lab')->where('case_key','supplier')->update(['content'=>'Approved supplier dummy text']);
        $this->lab()->table('training_lab')->where('case_key','privilege')->update(['role'=>'requester']);
        $this->lab()->table('training_lab')->where('case_key','material')->update(['name'=>'Training Solvent','stock'=>20,'reserved'=>0]);
        $this->lab()->table('training_lab')->where('case_key','workflow')->update(['stock'=>4,'reserved'=>0,'quantity'=>6,'status'=>'pending']);
        $this->lab()->table('training_lab')->where('case_key','race')->update(['stock'=>10,'reserved'=>0]);
        $this->lab()->table('training_audits')->where('case_key','logging')->delete();
        return ['message'=>'Training records reset'];
    }

}

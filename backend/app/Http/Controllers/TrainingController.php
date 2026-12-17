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
    // I-01: deny by default; every case names the roles it allows.
    private function allow(string ...$roles): void { abort_unless(in_array(auth()->user()->role,$roles,true),403); }

    public function run(Request $r,string $case)
    {
        if($case==='authentication') return $this->authenticate($r);
        abort_unless(auth()->check(),401);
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

    // I-02: the search term is a bound parameter, never part of the SQL text.
    private function report(Request $r)
    {
        $this->allow('admin','warehouse');
        $d=$r->validate(['search'=>'nullable|string|max:150']); $search=$d['search']??'';
        $like='%'.addcslashes($search,'%_\\').'%';
        $rows=$this->lab()->table('training_lab')->where('case_key','report')->where('name','like',$like)->orderBy('id')->get(['id','name','stock'])->all();
        return ['records'=>$rows,'count'=>count($rows)];
    }

    // I-08: only admins edit supplier notes, and notes are stored as plain text.
    private function supplier(Request $r)
    {
        $this->allow('admin');
        $d=$r->validate(['content'=>'required|string|max:2000']); $content=trim(strip_tags($d['content']));
        $row=$this->lab()->table('training_lab')->where('case_key','supplier')->orderBy('id')->first(); abort_unless($row,404);
        $this->lab()->table('training_lab')->where('id',$row->id)->update(['content'=>$content,'updated_at'=>now()]);
        return ['id'=>$row->id,'name'=>$row->name,'content'=>$content];
    }

    // I-04: a requester sees only their own record; another user's id answers 404, not 403,
    // so ids cannot be probed.
    private function requestDetail(Request $r)
    {
        $d=$r->validate(['id'=>'required|integer']); $q=$this->lab()->table('training_lab')->where('case_key','request')->where('id',$d['id']);
        if(auth()->user()->role!=='admin') $q->where('owner_id',auth()->id());
        $row=$q->first(); abort_unless($row,404);
        return ['id'=>$row->id,'name'=>$row->name,'content'=>$row->content,'status'=>$row->status,'owner_id'=>$row->owner_id];
    }

    // I-01: only admins change roles.
    private function privilege(Request $r)
    {
        $this->allow('admin');
        $d=$r->validate(['id'=>'required|integer','role'=>['required',Rule::in(['admin','warehouse','requester'])]]);
        $row=$this->lab()->table('training_lab')->where('case_key','privilege')->where('id',$d['id'])->first(); abort_unless($row,404);
        $this->lab()->table('training_lab')->where('id',$row->id)->update(['role'=>$d['role'],'updated_at'=>now()]);
        return ['id'=>$row->id,'name'=>$row->name,'role'=>$d['role']];
    }

    // I-09, I-21: PDF only, checked by extension and by content; the check keeps no file.
    private function upload(Request $r)
    {
        $this->allow('admin','warehouse');
        $d=$r->validate(['file'=>'required|file|mimes:pdf|mimetypes:application/pdf|max:10240']);
        $file=$d['file'];
        return ['name'=>basename($file->getClientOriginalName()),'stored'=>false,'mime'=>$file->getMimeType()];
    }

    // I-03: the training account needs its password; every failure looks the same.
    private function authenticate(Request $r)
    {
        $d=$r->validate(['email'=>'required|email','password'=>'nullable|string|max:150']);
        $row=$this->lab()->table('training_lab')->where('case_key','authentication')->first();
        $ok=$row && $d['email']==='training@cism.local' && !empty($d['password']) && Hash::check($d['password'],(string)$row->password_hash);
        return response()->json(['authenticated'=>$ok,'session'=>$ok?'training-session-only':null],$ok?200:401);
    }

    // I-05: admin only, pending only, and only against stock that is free.
    private function workflow(Request $r)
    {
        $this->allow('admin');
        $d=$r->validate(['id'=>'required|integer']);
        return $this->lab()->transaction(function()use($d){
            $row=$this->lab()->table('training_lab')->where('case_key','workflow')->where('id',$d['id'])->lockForUpdate()->first();
            abort_unless($row,404); abort_unless($row->status==='pending',409,'Request is not pending');
            abort_if($row->stock-$row->reserved<$row->quantity,422,'Insufficient available stock');
            $this->lab()->table('training_lab')->where('id',$row->id)->update(['status'=>'approved','updated_at'=>now()]);
            $this->lab()->table('training_lab')->where('id',$row->id)->increment('reserved',(float)$row->quantity);
            return ['status'=>'approved','reserved'=>(float)$row->reserved+(float)$row->quantity];
        });
    }

    // I-06: admins may rename; stock and reserved change only through movements and approvals.
    private function material(Request $r)
    {
        $this->allow('admin');
        $d=$r->validate(['id'=>'required|integer','name'=>'nullable|string|max:120','stock'=>'prohibited','reserved'=>'prohibited']);
        $row=$this->lab()->table('training_lab')->where('case_key','material')->where('id',$d['id'])->first(); abort_unless($row,404);
        if(isset($d['name'])) $this->lab()->table('training_lab')->where('id',$row->id)->update(['name'=>$d['name'],'updated_at'=>now()]);
        $updated=$this->lab()->table('training_lab')->find($row->id); return ['id'=>$updated->id,'name'=>$updated->name,'stock'=>$updated->stock,'reserved'=>$updated->reserved];
    }

    // I-07: check and reserve in one statement, so parallel requests cannot both pass the check.
    private function reserve(Request $r)
    {
        $this->allow('admin','warehouse');
        $d=$r->validate(['quantity'=>'required|numeric|min:0.01|max:1000']); $qty=(float)$d['quantity'];
        $row=$this->lab()->table('training_lab')->where('case_key','race')->first(); abort_unless($row,404);
        $done=$this->lab()->table('training_lab')->where('id',$row->id)->whereRaw('stock - reserved >= ?',[$qty])->increment('reserved',$qty);
        abort_if($done===0,422,'Insufficient available stock');
        $now=$this->lab()->table('training_lab')->find($row->id);
        return ['reserved'=>(float)$now->reserved,'stock'=>(float)$now->stock];
    }

    // I-14: the event is written, with who sent it and from where.
    private function logging(Request $r)
    {
        $d=$r->validate(['event'=>'required|string|max:80']);
        $this->lab()->table('training_audits')->insert(['case_key'=>'logging','actor_id'=>auth()->id(),'event'=>$d['event'],'details'=>json_encode(['ip'=>$r->ip()]),'created_at'=>now(),'updated_at'=>now()]);
        return ['recorded'=>$this->lab()->table('training_audits')->where('case_key','logging')->count(),'event'=>$d['event']];
    }

    public function reset()
    {
        $this->allow('admin');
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

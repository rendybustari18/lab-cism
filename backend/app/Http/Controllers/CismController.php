<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class CismController extends Controller
{
    private function log(string $event, array $details = []): void { DB::table('audit_logs')->insert(['user_id'=>auth()->id(),'event'=>$event,'ip'=>request()->ip(),'details'=>json_encode($details),'created_at'=>now(),'updated_at'=>now()]); }
    private function admin(): void { abort_unless(auth()->user()->role === 'admin', 403); }
    private function warehouse(): void { abort_unless(auth()->user()->role === 'warehouse', 403); }
    private function requester(): void { abort_unless(auth()->user()->role === 'requester', 403); }

    public function login(Request $r) { $d=$r->validate(['email'=>'required|email','password'=>'required|string']); $u=User::where('email',$d['email'])->first(); if(!$u || !$u->active || !Hash::check($d['password'],$u->password)){ DB::table('audit_logs')->insert(['user_id'=>$u?->id,'event'=>'login_failed','ip'=>$r->ip(),'details'=>'{}','created_at'=>now(),'updated_at'=>now()]); return response()->json(['message'=>'Invalid credentials'],422); } $this->log('login'); return ['token'=>$u->createToken('cism')->plainTextToken,'user'=>$u->only('id','name','email','role')]; }
    public function logout() { auth()->user()->currentAccessToken()->delete(); $this->log('logout'); return ['message'=>'Logged out']; }
    public function profile() { return auth()->user()->only('id','name','email','role'); }
    public function dashboard() { $this->admin(); return ['materials'=>DB::table('materials')->count(),'low_stock'=>DB::table('materials')->whereColumn('stock','<=','reorder_level')->count(),'pending_requests'=>DB::table('material_requests')->where('status','pending')->count(),'stock_chart'=>DB::table('materials')->orderBy('name')->limit(6)->get(['name','stock','reserved']),'recent_movements'=>DB::table('movements')->latest()->limit(8)->get()]; }
    public function index(string $table) { $allowed=['materials','suppliers','material_requests','movements','documents','audit_logs','users']; abort_unless(in_array($table,$allowed),404); $role=auth()->user()->role;
        if($table==='materials') abort_unless(in_array($role,['admin','warehouse','requester']),403);
        elseif($table==='suppliers'||$table==='users'||$table==='audit_logs') $this->admin();
        elseif($table==='movements'||$table==='documents') $this->warehouse();
        elseif($table==='material_requests') abort_unless(in_array($role,['admin','warehouse','requester']),403);
        $q=DB::table($table)->latest(); if($table==='users')$q->select(['id','name','email','role','active','created_at','updated_at']); if($table==='material_requests'){if($role==='requester')$q->where('user_id',auth()->id());if($role==='warehouse')$q->where('status','approved');} if(request('search') && in_array($table,['materials','suppliers','users'])) $q->where('name','ilike','%'.request('search').'%'); return $q->paginate(25); }
    public function store(Request $r,string $table) { $this->admin(); if($table==='users'){ $d=$r->validate(['name'=>'required|string|max:120','email'=>'required|email|unique:users','password'=>'required|string|min:10','role'=>['required',Rule::in(['admin','warehouse','requester'])]]); $u=User::create(['name'=>$d['name'],'email'=>$d['email'],'password'=>Hash::make($d['password']),'role'=>$d['role'],'active'=>true]); $this->log('user_created',['id'=>$u->id]); return $u->only('id','name','email','role','active'); }
        if($table==='materials'){ $d=$r->validate(['sku'=>'required|string|max:40|unique:materials','name'=>'required|string|max:120','hazard_class'=>'nullable|string|max:80','supplier_id'=>'nullable|exists:suppliers,id','reorder_level'=>'numeric|min:0','unit'=>'string|max:12']); $id=DB::table('materials')->insertGetId($d+['stock'=>0,'reserved'=>0,'created_at'=>now(),'updated_at'=>now()]); }
        elseif($table==='suppliers'){ $d=$r->validate(['name'=>'required|string|max:120','contact'=>'nullable|string|max:120','notes'=>'nullable|string|max:2000']); $id=DB::table($table)->insertGetId($d+['created_at'=>now(),'updated_at'=>now()]); }
        else abort(404); $this->log($table.'_created',['id'=>$id]); return DB::table($table)->find($id); }
    public function update(Request $r, string $table, int $id)
    {
        $this->admin();
        abort_unless(in_array($table, ['materials', 'suppliers', 'users']), 404);

        if ($table === 'users') {
            $user = User::findOrFail($id);
            $data = $r->validate([
                'name' => 'sometimes|string|max:120',
                'email' => ['sometimes', 'email', Rule::unique('users')->ignore($id)],
                'role' => ['sometimes', Rule::in(['admin', 'warehouse', 'requester'])],
                'active' => 'sometimes|boolean',
            ]);
            $revokeTokens = (isset($data['role']) && $data['role'] !== $user->role)
                || (isset($data['active']) && (bool) $data['active'] !== $user->active);

            DB::transaction(function () use ($id, $data, $user, $revokeTokens): void {
                DB::table('users')->where('id', $id)->update($data + ['updated_at' => now()]);
                if ($revokeTokens) {
                    $user->tokens()->delete();
                }
            });

            $this->log('users_updated', ['id' => $id]);
            return DB::table('users')->select(['id', 'name', 'email', 'role', 'active', 'created_at', 'updated_at'])->find($id);
        }

        if ($table === 'materials') {
            $data = $r->validate([
                'sku' => ['sometimes', 'string', 'max:40', Rule::unique('materials')->ignore($id)],
                'name' => 'sometimes|string|max:120',
                'hazard_class' => 'sometimes|nullable|string|max:80',
                'supplier_id' => 'sometimes|nullable|exists:suppliers,id',
                'reorder_level' => 'sometimes|numeric|min:0',
                'unit' => 'sometimes|string|max:12',
            ]);
        } else {
            $data = $r->validate([
                'name' => 'sometimes|string|max:120',
                'contact' => 'sometimes|nullable|string|max:120',
                'notes' => 'sometimes|nullable|string|max:2000',
            ]);
        }

        DB::table($table)->where('id', $id)->update($data + ['updated_at' => now()]);
        $this->log($table.'_updated', ['id' => $id]);

        return DB::table($table)->find($id);
    }
    public function destroy(string $table,int $id) { $this->admin(); abort_unless(in_array($table,['materials','suppliers','users']),404); DB::table($table)->where('id',$id)->delete(); $this->log($table.'_deleted',['id'=>$id]); return ['message'=>'Deleted']; }
    public function requestMaterial(Request $r) { $this->requester(); $d=$r->validate(['material_id'=>'required|exists:materials,id','quantity'=>'required|numeric|min:0.01','purpose'=>'required|string|max:500']); $id=DB::table('material_requests')->insertGetId($d+['user_id'=>auth()->id(),'status'=>'pending','created_at'=>now(),'updated_at'=>now()]); $this->log('request_created',['id'=>$id]); return DB::table('material_requests')->find($id); }
    public function requests() { $role=auth()->user()->role; abort_unless(in_array($role,['admin','warehouse','requester']),403); $q=DB::table('material_requests')->latest(); if($role==='requester') $q->where('user_id',auth()->id()); if($role==='warehouse')$q->where('status','approved'); return $q->paginate(25); }
    public function detail(int $id) { $role=auth()->user()->role; abort_unless(in_array($role,['admin','warehouse','requester']),403); $q=DB::table('material_requests')->where('material_requests.id',$id)->join('materials','materials.id','=','material_requests.material_id')->join('users','users.id','=','material_requests.user_id')->select('material_requests.*','materials.name as material_name','users.name as requester'); if($role==='requester') $q->where('user_id',auth()->id()); if($role==='warehouse')$q->whereIn('status',['approved','issued']); return $q->firstOrFail(); }
    public function decide(Request $r,int $id) { $this->admin(); $d=$r->validate(['decision'=>['required',Rule::in(['approved','rejected'])]]); DB::transaction(function()use($id,$d){$row=DB::table('material_requests')->where('id',$id)->lockForUpdate()->first(); abort_unless($row && $row->status==='pending',409); if($d['decision']==='approved'){ $m=DB::table('materials')->where('id',$row->material_id)->lockForUpdate()->first(); abort_if($m->stock-$m->reserved<$row->quantity,422,'Insufficient available stock'); DB::table('materials')->where('id',$m->id)->increment('reserved',$row->quantity); } DB::table('material_requests')->where('id',$id)->update(['status'=>$d['decision'],'approved_by'=>auth()->id(),'updated_at'=>now()]); }); $this->log('request_'.$d['decision'],['id'=>$id]); return $this->detailAdmin($id); }
    private function detailAdmin($id){ return DB::table('material_requests')->find($id); }
    public function issue(int $id) { $this->warehouse(); DB::transaction(function()use($id){$row=DB::table('material_requests')->where('id',$id)->lockForUpdate()->first(); abort_unless($row && $row->status==='approved',409); $m=DB::table('materials')->where('id',$row->material_id)->lockForUpdate()->first(); abort_if($m->stock<$row->quantity || $m->reserved<$row->quantity,422); DB::table('materials')->where('id',$m->id)->decrement('stock',$row->quantity); DB::table('materials')->where('id',$m->id)->decrement('reserved',$row->quantity); DB::table('material_requests')->where('id',$id)->update(['status'=>'issued','updated_at'=>now()]); DB::table('movements')->insert(['material_id'=>$m->id,'user_id'=>auth()->id(),'type'=>'out','quantity'=>$row->quantity,'reference'=>'Request '.$id,'created_at'=>now(),'updated_at'=>now()]); }); $this->log('request_issued',['id'=>$id]); return ['message'=>'Issued']; }
    public function movement(Request $r) { $this->warehouse(); $d=$r->validate(['material_id'=>'required|exists:materials,id','type'=>['required',Rule::in(['in','out'])],'quantity'=>'required|numeric|min:0.01']); DB::transaction(function()use($d){$m=DB::table('materials')->where('id',$d['material_id'])->lockForUpdate()->first(); if($d['type']==='out') abort_if($m->stock-$m->reserved<$d['quantity'],422,'Insufficient available stock'); DB::table('materials')->where('id',$m->id)->{$d['type']==='in'?'increment':'decrement'}('stock',$d['quantity']); DB::table('movements')->insert($d+['user_id'=>auth()->id(),'created_at'=>now(),'updated_at'=>now()]); }); $this->log('stock_'.$d['type'],$d); return ['message'=>'Stock updated']; }
    public function upload(Request $r) { $this->warehouse(); $d=$r->validate(['material_id'=>'required|exists:materials,id','file'=>'required|file|mimes:pdf|mimetypes:application/pdf|max:10240']); $f=$d['file']; $stream=fopen($f->getRealPath(),'rb'); $signature=$stream?fread($stream,5):false; if(is_resource($stream))fclose($stream); abort_unless($signature==='%PDF-',422,'Invalid PDF signature'); $path=$f->store('sds','local'); $name=basename(str_replace('\\','/',$f->getClientOriginalName())); $name=preg_replace('/[\x00-\x1F\x7F]/','',$name) ?: 'safety-data-sheet.pdf'; $id=DB::table('documents')->insertGetId(['material_id'=>$d['material_id'],'name'=>$name,'path'=>$path,'user_id'=>auth()->id(),'created_at'=>now(),'updated_at'=>now()]); $this->log('sds_uploaded',['id'=>$id]); return DB::table('documents')->find($id); }
    public function download(int $id) { $this->warehouse(); $doc=DB::table('documents')->find($id); abort_unless($doc,404); return Storage::disk('local')->download($doc->path,$doc->name); }
    public function removeDocument(int $id) { $this->warehouse(); $doc=DB::table('documents')->find($id); abort_unless($doc,404); Storage::disk('local')->delete($doc->path); DB::table('documents')->where('id',$id)->delete(); $this->log('sds_deleted',['id'=>$id]); return ['message'=>'Deleted']; }
    public function report(Request $r) { abort_unless(in_array(auth()->user()->role,['admin','warehouse']),403); $d=$r->validate(['type'=>['nullable',Rule::in(['inventory','movements'])],'search'=>'nullable|string|max:120','low'=>'nullable|boolean','from'=>'nullable|date','to'=>'nullable|date|after_or_equal:from']); $type=$d['type']??'inventory'; if($type==='movements'){ $q=DB::table('movements')->join('materials','materials.id','=','movements.material_id')->join('users','users.id','=','movements.user_id')->select('movements.created_at','materials.sku','materials.name as material','movements.type','movements.quantity','movements.reference','users.name as actor'); if(!empty($d['from']))$q->whereDate('movements.created_at','>=',$d['from']); if(!empty($d['to']))$q->whereDate('movements.created_at','<=',$d['to']); if(!empty($d['search']))$q->where('materials.name','ilike','%'.$d['search'].'%'); $headers=['Date','SKU','Material','Type','Quantity','Reference','Actor']; } else { $q=DB::table('materials')->leftJoin('suppliers','suppliers.id','=','materials.supplier_id')->select('materials.sku','materials.name','materials.stock','materials.reserved','materials.reorder_level','suppliers.name as supplier'); if(!empty($d['search']))$q->where('materials.name','ilike','%'.$d['search'].'%'); if(!empty($d['low']))$q->whereColumn('stock','<=','reorder_level'); $headers=['SKU','Material','Stock','Reserved','Reorder','Supplier']; } $filename=$type==='movements'?'movement.csv':'inventory.csv'; $response=response()->streamDownload(function()use($q,$headers){$o=fopen('php://output','w');fputcsv($o,$headers);foreach($q->get() as $row)fputcsv($o,(array)$row);fclose($o);},$filename); $response->headers->set('Content-Type','text/csv; charset=UTF-8'); return $response; }
}

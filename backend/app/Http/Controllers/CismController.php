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
    private const USER_FIELDS = ['id', 'name', 'email', 'role', 'active', 'created_at', 'updated_at'];

    private function log(string $event, array $details = [], ?int $actorId = null): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => $actorId ?? auth()->id(),
            'event' => $event,
            'ip' => request()->ip(),
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    private function admin(): void { abort_unless(auth()->user()->role === 'admin', 403); }
    private function warehouse(): void { abort_unless(auth()->user()->role === 'warehouse', 403); }
    private function requester(): void { abort_unless(auth()->user()->role === 'requester', 403); }

    public function login(Request $request)
    {
        $input = $request->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:255']);
        $candidate = User::where('email', $input['email'])->first();
        $valid = Hash::check($input['password'], $candidate?->password ?? '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi');
        if ($candidate && $valid) {
            $session = DB::transaction(function () use ($candidate) {
                $user = User::lockForUpdate()->find($candidate->id);
                if (!$user?->active || $user->password !== $candidate->password) {
                    return null;
                }

                $this->log('login', actorId: $user->id);
                return [
                    'token' => $user->createToken('cism', ['*'], now()->addMinutes((int) config('sanctum.expiration')))->plainTextToken,
                    'user' => $user->only('id', 'name', 'email', 'role'),
                ];
            });
            if ($session !== null) {
                return response()->json($session)->header('Cache-Control', 'no-store');
            }
        }

        $this->log('login_failed', actorId: $candidate?->id);
        return response()->json(['message' => 'Invalid credentials'], 422)->header('Cache-Control', 'no-store');
    }
    public function logout()
    {
        DB::transaction(function () {
            auth()->user()->currentAccessToken()->delete();
            $this->log('logout');
        });
        return ['message' => 'Logged out'];
    }
    public function profile() { return auth()->user()->only('id','name','email','role'); }
    public function dashboard() { $this->admin(); return ['materials'=>DB::table('materials')->count(),'low_stock'=>DB::table('materials')->whereColumn('stock','<=','reorder_level')->count(),'pending_requests'=>DB::table('material_requests')->where('status','pending')->count(),'stock_chart'=>DB::table('materials')->orderBy('name')->limit(6)->get(['name','stock','reserved']),'recent_movements'=>DB::table('movements')->latest()->limit(8)->get()]; }
    public function index(string $table) { $allowed=['materials','suppliers','material_requests','movements','documents','audit_logs','users']; abort_unless(in_array($table,$allowed),404); $role=auth()->user()->role;
        if($table==='materials') abort_unless(in_array($role,['admin','warehouse','requester']),403);
        elseif($table==='suppliers'||$table==='users'||$table==='audit_logs') $this->admin();
        elseif($table==='movements'||$table==='documents') $this->warehouse();
        elseif($table==='material_requests') abort_unless(in_array($role,['admin','warehouse','requester']),403);
        $q=DB::table($table)->latest(); if($table==='users') $q->select(self::USER_FIELDS); if($table==='documents') $q->select(['id','material_id','name','user_id','created_at','updated_at']); if($table==='material_requests'){if($role==='requester')$q->where('user_id',auth()->id());if($role==='warehouse')$q->where('status','approved');} if(request('search') && in_array($table,['materials','suppliers','users'])) $q->where('name','ilike','%'.request('search').'%'); return $q->paginate(25); }
    public function store(Request $r,string $table) { $this->admin(); return DB::transaction(function () use ($r, $table) { if($table==='users'){ $d=$r->validate(['name'=>'required|string|max:120','email'=>'required|email|unique:users','password'=>'required|string|min:10','role'=>['required',Rule::in(['admin','warehouse','requester'])]]); $u=User::create(['name'=>$d['name'],'email'=>$d['email'],'password'=>Hash::make($d['password']),'role'=>$d['role'],'active'=>true]); $this->log('user_created',['id'=>$u->id]); return $u->only('id','name','email','role','active'); }
        if($table==='materials'){ $d=$r->validate(['sku'=>'required|string|max:40|unique:materials','name'=>'required|string|max:120','hazard_class'=>'nullable|string|max:80','supplier_id'=>'nullable|exists:suppliers,id','reorder_level'=>'numeric|min:0','unit'=>'string|max:12']); $id=DB::table('materials')->insertGetId($d+['stock'=>0,'reserved'=>0,'created_at'=>now(),'updated_at'=>now()]); }
        elseif($table==='suppliers'){ $d=$r->validate(['name'=>'required|string|max:120','contact'=>'nullable|string|max:120','notes'=>'nullable|string|max:2000']); $id=DB::table($table)->insertGetId($d+['created_at'=>now(),'updated_at'=>now()]); }
        else abort(404); $this->log($table.'_created',['id'=>$id]); return DB::table($table)->find($id); }); }
    public function update(Request $r,string $table,int $id) { $this->admin(); abort_unless(in_array($table,['materials','suppliers','users']),404); if($table==='users'){$data=$r->validate(['name'=>'sometimes|string|max:120','email'=>['sometimes','email',Rule::unique('users')->ignore($id)],'role'=>['sometimes',Rule::in(['admin','warehouse','requester'])],'active'=>'sometimes|boolean']);} elseif($table==='materials'){$data=$r->validate(['sku'=>['sometimes','string','max:40',Rule::unique('materials')->ignore($id)],'name'=>'sometimes|string|max:120','hazard_class'=>'sometimes|nullable|string|max:80','supplier_id'=>'sometimes|nullable|exists:suppliers,id','reorder_level'=>'sometimes|numeric|min:0','unit'=>'sometimes|string|max:12']);} else {$data=$r->validate(['name'=>'sometimes|string|max:120','contact'=>'sometimes|nullable|string|max:120','notes'=>'sometimes|nullable|string|max:2000']);} 
        return DB::transaction(function () use ($table, $id, $data) {
            $query = DB::table($table)->where('id', $id);
            $previous = (clone $query)->lockForUpdate()->first();
            abort_unless($previous, 404);
            $query->update($data + ['updated_at' => now()]);
            if ($table === 'users' && ((!($data['active'] ?? true)) || (isset($data['role']) && $data['role'] !== $previous->role))) {
                DB::table('personal_access_tokens')->where('tokenable_type', (new User)->getMorphClass())->where('tokenable_id', $id)->delete();
            }
            $this->log($table.'_updated', ['id' => $id]);
            return DB::table($table)->where('id', $id)->first($table === 'users' ? self::USER_FIELDS : ['*']);
        });
     }
    public function destroy(string $table,int $id) { $this->admin(); abort_unless(in_array($table,['materials','suppliers','users']),404); DB::transaction(function () use ($table, $id) {
            $query = DB::table($table)->where('id', $id);
            abort_unless((clone $query)->lockForUpdate()->first(), 404);
            abort_if($table === 'users' && $id === auth()->id(), 422, 'Cannot delete your own account.');
            if ($table === 'users') {
                DB::table('personal_access_tokens')->where('tokenable_type', (new User)->getMorphClass())->where('tokenable_id', $id)->delete();
            }
            abort_if($table === 'materials' && DB::table('documents')->where('material_id', $id)->exists(), 409, 'Remove SDS documents before deleting the material.');
            $query->delete();
            $this->log($table.'_deleted', ['id' => $id]);
        }); return ['message'=>'Deleted']; }
    public function requestMaterial(Request $r) { $this->requester(); $d=$r->validate(['material_id'=>'required|exists:materials,id','quantity'=>'required|numeric|decimal:0,2|min:0.01|max:9999999999.99','purpose'=>'required|string|max:500']); return DB::transaction(function () use ($d) { $id=DB::table('material_requests')->insertGetId($d+['user_id'=>auth()->id(),'status'=>'pending','created_at'=>now(),'updated_at'=>now()]); $this->log('request_created',['id'=>$id]); return DB::table('material_requests')->find($id); }); }
    public function requests() { $role=auth()->user()->role; abort_unless(in_array($role,['admin','warehouse','requester']),403); $q=DB::table('material_requests')->latest(); if($role==='requester') $q->where('user_id',auth()->id()); if($role==='warehouse')$q->where('status','approved'); return $q->paginate(25); }
    public function detail(int $id) { $role=auth()->user()->role; abort_unless(in_array($role,['admin','warehouse','requester']),403); $q=DB::table('material_requests')->where('material_requests.id',$id)->join('materials','materials.id','=','material_requests.material_id')->join('users','users.id','=','material_requests.user_id')->select('material_requests.*','materials.name as material_name','users.name as requester'); if($role==='requester') $q->where('user_id',auth()->id()); if($role==='warehouse')$q->where('status','approved'); return $q->firstOrFail(); }
    public function decide(Request $r,int $id) { $this->admin(); $d=$r->validate(['decision'=>['required',Rule::in(['approved','rejected'])]]); DB::transaction(function()use($id,$d){$row=DB::table('material_requests')->where('id',$id)->lockForUpdate()->first(); abort_unless($row && $row->status==='pending',409); if($d['decision']==='approved'){ $m=DB::table('materials')->where('id',$row->material_id)->lockForUpdate()->first(); abort_if($m->stock-$m->reserved<$row->quantity,422,'Insufficient available stock'); DB::table('materials')->where('id',$m->id)->increment('reserved',$row->quantity); } DB::table('material_requests')->where('id',$id)->update(['status'=>$d['decision'],'approved_by'=>auth()->id(),'updated_at'=>now()]); $this->log('request_'.$d['decision'],['id'=>$id]); }); return $this->detailAdmin($id); }
    private function detailAdmin($id){ return DB::table('material_requests')->find($id); }
    public function issue(int $id) { $this->warehouse(); DB::transaction(function()use($id){$row=DB::table('material_requests')->where('id',$id)->lockForUpdate()->first(); abort_unless($row && $row->status==='approved',409); $m=DB::table('materials')->where('id',$row->material_id)->lockForUpdate()->first(); abort_if($m->stock<$row->quantity || $m->reserved<$row->quantity,422); DB::update('UPDATE materials SET stock = stock - ?, reserved = reserved - ?, updated_at = ? WHERE id = ?', [$row->quantity, $row->quantity, now(), $m->id]); DB::table('material_requests')->where('id',$id)->update(['status'=>'issued','updated_at'=>now()]); DB::table('movements')->insert(['material_id'=>$m->id,'user_id'=>auth()->id(),'type'=>'out','quantity'=>$row->quantity,'reference'=>'Request '.$id,'created_at'=>now(),'updated_at'=>now()]); $this->log('request_issued',['id'=>$id]); }); return ['message'=>'Issued']; }
    public function movement(Request $r) { $this->warehouse(); $d=$r->validate(['material_id'=>'required|exists:materials,id','type'=>['required',Rule::in(['in','out'])],'quantity'=>'required|numeric|decimal:0,2|min:0.01|max:9999999999.99']); DB::transaction(function()use($d){$m=DB::table('materials')->where('id',$d['material_id'])->lockForUpdate()->first(); if($d['type']==='out') abort_if($m->stock-$m->reserved<$d['quantity'],422,'Insufficient available stock'); DB::table('materials')->where('id',$m->id)->{$d['type']==='in'?'increment':'decrement'}('stock',$d['quantity']); DB::table('movements')->insert($d+['user_id'=>auth()->id(),'created_at'=>now(),'updated_at'=>now()]); $this->log('stock_'.$d['type'],$d); }); return ['message'=>'Stock updated']; }
    public function upload(Request $request)
    {
        $this->warehouse();
        $input = $request->validate([
            'material_id' => 'required|exists:materials,id',
            'file' => 'required|file|mimes:pdf|extensions:pdf|max:10240',
        ]);
        $file = $input['file'];
        $name = basename($file->getClientOriginalName());
        abort_if(strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name), 422, 'Invalid document name.');
        $path = null;
        try {
            return DB::transaction(function () use ($input, $file, $name, &$path) {
                $materialId = $input['material_id'];
                abort_unless(DB::table('materials')->where('id', $materialId)->lockForUpdate()->first(), 404);
                abort_if(DB::table('documents')->where('material_id', $materialId)->count() >= 20, 422, 'Document limit reached for this material.');
                $path = $file->store('sds', 'local');
                abort_unless($path, 503, 'Document storage unavailable.');
                $id = DB::table('documents')->insertGetId([
                    'material_id' => $materialId, 'name' => $name, 'path' => $path,
                    'user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->log('sds_uploaded', ['id' => $id]);
                return DB::table('documents')->where('id', $id)->first(['id', 'material_id', 'name', 'created_at']);
            });
        } catch (\Throwable $error) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }
    }
    public function download(int $id) { $this->warehouse(); $doc=DB::table('documents')->find($id); abort_unless($doc && Storage::disk('local')->exists($doc->path),404); return Storage::disk('local')->download($doc->path,$doc->name,['Content-Type'=>'application/pdf','Cache-Control'=>'private, no-store']); }
    public function removeDocument(int $id)
    {
        $this->warehouse();
        $path = DB::transaction(function () use ($id) {
            $query = DB::table('documents')->where('id', $id);
            $document = (clone $query)->lockForUpdate()->first();
            abort_unless($document, 404);
            $query->delete();
            $this->log('sds_deleted', ['id' => $id]);
            return $document->path;
        });
        if (!Storage::disk('local')->delete($path)) {
            report(new \RuntimeException('SDS file cleanup failed for document '.$id));
        }
        return ['message' => 'Deleted'];
    }
    public function report(Request $r) { abort_unless(in_array(auth()->user()->role,['admin','warehouse']),403); $d=$r->validate(['type'=>['nullable',Rule::in(['inventory','movements'])],'search'=>'nullable|string|max:120','low'=>'nullable|boolean','from'=>'nullable|date','to'=>'nullable|date|after_or_equal:from']); $type=$d['type']??'inventory'; if($type==='movements'){ $q=DB::table('movements')->join('materials','materials.id','=','movements.material_id')->join('users','users.id','=','movements.user_id')->select('movements.created_at','materials.sku','materials.name as material','movements.type','movements.quantity','movements.reference','users.name as actor'); if(!empty($d['from']))$q->whereDate('movements.created_at','>=',$d['from']); if(!empty($d['to']))$q->whereDate('movements.created_at','<=',$d['to']); if(!empty($d['search']))$q->where('materials.name','ilike','%'.$d['search'].'%'); $headers=['Date','SKU','Material','Type','Quantity','Reference','Actor']; } else { $q=DB::table('materials')->leftJoin('suppliers','suppliers.id','=','materials.supplier_id')->select('materials.sku','materials.name','materials.stock','materials.reserved','materials.reorder_level','suppliers.name as supplier'); if(!empty($d['search']))$q->where('materials.name','ilike','%'.$d['search'].'%'); if(!empty($d['low']))$q->whereColumn('stock','<=','reorder_level'); $headers=['SKU','Material','Stock','Reserved','Reorder','Supplier']; } $filename=$type==='movements'?'movement.csv':'inventory.csv'; 
        $sortColumn = $type === 'movements' ? 'movements.id' : 'materials.id';
        $rows = $q->orderBy($sortColumn)->limit(10001)->get();
        abort_if($rows->count() > 10000, 422, 'Narrow your filters to export up to 10,000 rows.');
        $response = response()->streamDownload(function () use ($rows, $headers) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers, escape: '');
            foreach ($rows as $row) {
                $cells = array_map(static function ($value) {
                    if (is_string($value) && preg_match('/^[\x00-\x20\p{Z}\x{FEFF}]*[=+\-@＝＋－＠]|^[\t\r\n]/u', $value)) {
                        return "'".$value;
                    }
                    return $value;
                }, (array) $row);
                fputcsv($out, $cells, escape: '');
            }
            fclose($out);
        }, $filename);
     $response->headers->set('Cache-Control', 'private, no-store'); $response->headers->set('Content-Type','text/csv; charset=UTF-8'); return $response; }
}

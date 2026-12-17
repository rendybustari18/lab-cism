<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class CismController extends Controller
{
    private const USER_COLUMNS = ['id', 'name', 'email', 'role', 'active', 'created_at', 'updated_at'];
    private const DOCUMENT_COLUMNS = ['id', 'material_id', 'name', 'user_id', 'created_at', 'updated_at'];
    private const MAX_DECIMAL = 9999999999; // decimal(12,2) upper bound

    // ---------------------------------------------------------------- helpers

    private function log(string $event, array $details = []): void
    {
        DB::table('audit_logs')->insert(['user_id' => auth()->id(), 'event' => $event, 'ip' => request()->ip(), 'details' => json_encode($details), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Role gate. Denied attempts are written to the audit log. */
    private function allow(string ...$roles): void
    {
        $user = auth()->user();
        if (! $user || ! in_array($user->role, $roles, true)) {
            $this->log('access_denied', ['method' => request()->method(), 'path' => request()->path()]);
            abort(403, 'Forbidden');
        }
    }

    private function admin(): void { $this->allow('admin'); }
    private function warehouse(): void { $this->allow('warehouse'); }
    private function requester(): void { $this->allow('requester'); }

    /** Escape LIKE wildcards so user input is matched literally. */
    private function like(string $value): string
    {
        return '%'.addcslashes($value, '%_\\').'%';
    }

    private function revokeTokens(int $userId): void
    {
        User::whereKey($userId)->first()?->tokens()->delete();
    }

    private function activeAdminsExcept(int $userId): int
    {
        return DB::table('users')->where('role', 'admin')->where('active', true)->where('id', '!=', $userId)->count();
    }

    /** Neutralise spreadsheet formula injection (CSV injection). */
    private function csvSafe(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && ! is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $value)) {
            return "'".$value;
        }

        return $value;
    }

    // ------------------------------------------------------------------- auth

    public function login(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:190', 'password' => 'required|string|max:200']);
        $email = Str::lower($d['email']);
        $key = 'login:'.$email.'|'.$r->ip();
        $max = config('cism.login_max_attempts');

        if (RateLimiter::tooManyAttempts($key, $max)) {
            DB::table('audit_logs')->insert(['user_id' => null, 'event' => 'login_locked', 'ip' => $r->ip(), 'details' => json_encode(['email' => $email]), 'created_at' => now(), 'updated_at' => now()]);

            return response()->json(['message' => 'Too many failed attempts. Try again later.'], 429)->header('Retry-After', (string) RateLimiter::availableIn($key));
        }

        $u = User::where('email', $email)->first();
        if ($u) {
            $valid = Hash::check($d['password'], $u->password);
        } else {
            Hash::make($d['password']); // equalise timing so unknown accounts cannot be enumerated
            $valid = false;
        }

        if (! $u || ! $valid || ! $u->active) {
            RateLimiter::hit($key, config('cism.login_decay_seconds'));
            DB::table('audit_logs')->insert(['user_id' => $u?->id, 'event' => 'login_failed', 'ip' => $r->ip(), 'details' => json_encode(['email' => $email]), 'created_at' => now(), 'updated_at' => now()]);

            return response()->json(['message' => 'Invalid credentials'], 422);
        }

        RateLimiter::clear($key);
        auth()->setUser($u);
        $this->log('login');

        return ['token' => $u->createToken('cism')->plainTextToken, 'user' => $u->only('id', 'name', 'email', 'role')];
    }

    public function logout()
    {
        auth()->user()->currentAccessToken()->delete();
        $this->log('logout');

        return ['message' => 'Logged out'];
    }

    public function profile() { return auth()->user()->only('id', 'name', 'email', 'role'); }

    public function dashboard()
    {
        $this->admin();

        return [
            'materials' => DB::table('materials')->count(),
            'low_stock' => DB::table('materials')->whereColumn('stock', '<=', 'reorder_level')->count(),
            'pending_requests' => DB::table('material_requests')->where('status', 'pending')->count(),
            'stock_chart' => DB::table('materials')->orderBy('name')->limit(6)->get(['name', 'stock', 'reserved']),
            'recent_movements' => DB::table('movements')->latest()->limit(8)->get(),
        ];
    }

    // ------------------------------------------------------------------ lists

    public function index(Request $r, string $table)
    {
        $allowed = ['materials', 'suppliers', 'material_requests', 'movements', 'documents', 'audit_logs', 'users'];
        abort_unless(in_array($table, $allowed, true), 404);
        $r->validate(['search' => 'nullable|string|max:100']);
        $role = auth()->user()->role;

        match ($table) {
            'materials', 'material_requests' => $this->allow('admin', 'warehouse', 'requester'),
            'suppliers', 'users', 'audit_logs' => $this->admin(),
            'movements', 'documents' => $this->warehouse(),
        };

        $q = DB::table($table);
        if ($table === 'users') {
            $q->select(self::USER_COLUMNS);          // never expose password hash / remember_token
        } elseif ($table === 'documents') {
            $q->select(self::DOCUMENT_COLUMNS);      // never expose internal storage path
        }
        $q->latest();

        if ($table === 'material_requests') {
            if ($role === 'requester') $q->where('user_id', auth()->id());
            if ($role === 'warehouse') $q->where('status', 'approved');
        }
        if ($r->filled('search') && in_array($table, ['materials', 'suppliers', 'users'], true)) {
            $q->where('name', 'ilike', $this->like($r->input('search')));
        }

        return $q->paginate(25);
    }

    // ------------------------------------------------------------------- CRUD

    public function store(Request $r, string $table)
    {
        $this->admin();

        if ($table === 'users') {
            if (is_string($r->input('email'))) $r->merge(['email' => Str::lower(trim($r->input('email')))]);
            $d = $r->validate([
                'name' => 'required|string|max:120',
                'email' => 'required|email|max:190|unique:users',
                'password' => ['required', 'string', 'max:72', Password::min(10)->mixedCase()->numbers()->symbols()],
                'role' => ['required', Rule::in(['admin', 'warehouse', 'requester'])],
            ]);
            $u = User::create(['name' => $d['name'], 'email' => $d['email'], 'password' => Hash::make($d['password']), 'role' => $d['role'], 'active' => true]);
            $this->log('user_created', ['id' => $u->id, 'role' => $u->role]);

            return $u->only('id', 'name', 'email', 'role', 'active');
        }

        if ($table === 'materials') {
            $d = $r->validate([
                'sku' => 'required|string|max:40|unique:materials',
                'name' => 'required|string|max:120',
                'hazard_class' => 'nullable|string|max:80',
                'supplier_id' => 'nullable|exists:suppliers,id',
                'reorder_level' => 'nullable|numeric|min:0|max:'.self::MAX_DECIMAL,
                'unit' => 'nullable|string|max:12',
            ]);
            $row = [
                'sku' => $d['sku'], 'name' => $d['name'],
                'hazard_class' => $d['hazard_class'] ?? 'General',
                'supplier_id' => $d['supplier_id'] ?? null,
                'reorder_level' => $d['reorder_level'] ?? 10,
                'unit' => $d['unit'] ?? 'L',
                'stock' => 0, 'reserved' => 0, 'created_at' => now(), 'updated_at' => now(),
            ];
            $id = DB::table('materials')->insertGetId($row);
        } elseif ($table === 'suppliers') {
            $d = $r->validate(['name' => 'required|string|max:120', 'contact' => 'nullable|string|max:120', 'notes' => 'nullable|string|max:2000']);
            $id = DB::table('suppliers')->insertGetId($d + ['created_at' => now(), 'updated_at' => now()]);
        } else {
            abort(404);
        }

        $this->log($table.'_created', ['id' => $id]);

        return DB::table($table)->find($id);
    }

    public function update(Request $r, string $table, int $id)
    {
        $this->admin();
        abort_unless(in_array($table, ['materials', 'suppliers', 'users'], true), 404);
        abort_unless(DB::table($table)->where('id', $id)->exists(), 404);

        if ($table === 'users') {
            if (is_string($r->input('email'))) $r->merge(['email' => Str::lower(trim($r->input('email')))]);
            $data = $r->validate([
                'name' => 'sometimes|string|max:120',
                'email' => ['sometimes', 'email', 'max:190', Rule::unique('users')->ignore($id)],
                'role' => ['sometimes', Rule::in(['admin', 'warehouse', 'requester'])],
                'active' => 'sometimes|boolean',
            ]);

            $target = DB::table('users')->find($id);
            $losesAdmin = $target->role === 'admin' && $target->active
                && ((isset($data['role']) && $data['role'] !== 'admin') || (array_key_exists('active', $data) && ! $data['active']));
            if ($losesAdmin && $id === auth()->id()) {
                abort(422, 'You cannot demote or disable your own account.');
            }
            if ($losesAdmin && $this->activeAdminsExcept($id) === 0) {
                abort(422, 'At least one active admin must remain.');
            }

            DB::table('users')->where('id', $id)->update($data + ['updated_at' => now()]);
            // Privilege or status change must take effect immediately: kill existing sessions.
            if ((isset($data['role']) && $data['role'] !== $target->role) || (array_key_exists('active', $data) && ! $data['active'])) {
                $this->revokeTokens($id);
            }
            $this->log('users_updated', ['id' => $id, 'fields' => array_keys($data)]);

            return DB::table('users')->where('id', $id)->first(self::USER_COLUMNS);
        }

        if ($table === 'materials') {
            $data = $r->validate([
                'sku' => ['sometimes', 'string', 'max:40', Rule::unique('materials')->ignore($id)],
                'name' => 'sometimes|string|max:120',
                'hazard_class' => 'sometimes|nullable|string|max:80',
                'supplier_id' => 'sometimes|nullable|exists:suppliers,id',
                'reorder_level' => 'sometimes|numeric|min:0|max:'.self::MAX_DECIMAL,
                'unit' => 'sometimes|string|max:12',
            ]);
            if (array_key_exists('hazard_class', $data) && $data['hazard_class'] === null) $data['hazard_class'] = 'General';
        } else {
            $data = $r->validate(['name' => 'sometimes|string|max:120', 'contact' => 'sometimes|nullable|string|max:120', 'notes' => 'sometimes|nullable|string|max:2000']);
        }

        DB::table($table)->where('id', $id)->update($data + ['updated_at' => now()]);
        $this->log($table.'_updated', ['id' => $id]);

        return DB::table($table)->find($id);
    }

    public function destroy(string $table, int $id)
    {
        $this->admin();
        abort_unless(in_array($table, ['materials', 'suppliers', 'users'], true), 404);
        abort_unless(DB::table($table)->where('id', $id)->exists(), 404);

        if ($table === 'users') {
            if ($id === auth()->id()) abort(422, 'You cannot delete your own account.');
            $target = DB::table('users')->find($id);
            if ($target->role === 'admin' && $target->active && $this->activeAdminsExcept($id) === 0) {
                abort(422, 'At least one active admin must remain.');
            }
        }

        $files = $table === 'materials' ? DB::table('documents')->where('material_id', $id)->pluck('path')->all() : [];
        try {
            DB::transaction(function () use ($table, $id) {
                if ($table === 'users') $this->revokeTokens($id);
                DB::table($table)->where('id', $id)->delete();
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23503') { // foreign_key_violation
                abort(409, 'Record is referenced by other data and cannot be deleted. Disable it instead.');
            }
            throw $e;
        }
        foreach ($files as $path) Storage::disk('local')->delete($path);

        $this->log($table.'_deleted', ['id' => $id]);

        return ['message' => 'Deleted'];
    }

    // --------------------------------------------------------------- requests

    public function requestMaterial(Request $r)
    {
        $this->requester();
        $d = $r->validate(['material_id' => 'required|exists:materials,id', 'quantity' => 'required|numeric|min:0.01|max:'.self::MAX_DECIMAL, 'purpose' => 'required|string|max:500']);
        $id = DB::table('material_requests')->insertGetId($d + ['user_id' => auth()->id(), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->log('request_created', ['id' => $id]);

        return DB::table('material_requests')->find($id);
    }

    public function requests()
    {
        $role = auth()->user()->role;
        $this->allow('admin', 'warehouse', 'requester');
        $q = DB::table('material_requests')->latest();
        if ($role === 'requester') $q->where('user_id', auth()->id());
        if ($role === 'warehouse') $q->where('status', 'approved');

        return $q->paginate(25);
    }

    public function detail(int $id)
    {
        $role = auth()->user()->role;
        $this->allow('admin', 'warehouse', 'requester');
        $q = DB::table('material_requests')->where('material_requests.id', $id)
            ->join('materials', 'materials.id', '=', 'material_requests.material_id')
            ->join('users', 'users.id', '=', 'material_requests.user_id')
            ->select('material_requests.*', 'materials.name as material_name', 'users.name as requester');
        if ($role === 'requester') $q->where('material_requests.user_id', auth()->id());
        if ($role === 'warehouse') $q->whereIn('material_requests.status', ['approved', 'issued']);

        return $q->firstOrFail();
    }

    public function decide(Request $r, int $id)
    {
        $this->admin();
        $d = $r->validate(['decision' => ['required', Rule::in(['approved', 'rejected'])]]);
        DB::transaction(function () use ($id, $d) {
            $row = DB::table('material_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_unless($row->status === 'pending', 409, 'Request is no longer pending');
            if ($d['decision'] === 'approved') {
                $m = DB::table('materials')->where('id', $row->material_id)->lockForUpdate()->first();
                abort_if($m->stock - $m->reserved < $row->quantity, 422, 'Insufficient available stock');
                DB::table('materials')->where('id', $m->id)->increment('reserved', $row->quantity);
            }
            DB::table('material_requests')->where('id', $id)->update(['status' => $d['decision'], 'approved_by' => auth()->id(), 'updated_at' => now()]);
        });
        $this->log('request_'.$d['decision'], ['id' => $id]);

        return DB::table('material_requests')->find($id);
    }

    public function issue(int $id)
    {
        $this->warehouse();
        DB::transaction(function () use ($id) {
            $row = DB::table('material_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_unless($row->status === 'approved', 409, 'Request is not approved');
            $m = DB::table('materials')->where('id', $row->material_id)->lockForUpdate()->first();
            abort_if($m->stock < $row->quantity || $m->reserved < $row->quantity, 422, 'Insufficient stock or reservation');
            DB::table('materials')->where('id', $m->id)->decrement('stock', $row->quantity);
            DB::table('materials')->where('id', $m->id)->decrement('reserved', $row->quantity);
            DB::table('material_requests')->where('id', $id)->update(['status' => 'issued', 'updated_at' => now()]);
            DB::table('movements')->insert(['material_id' => $m->id, 'user_id' => auth()->id(), 'type' => 'out', 'quantity' => $row->quantity, 'reference' => 'Request '.$id, 'created_at' => now(), 'updated_at' => now()]);
        });
        $this->log('request_issued', ['id' => $id]);

        return ['message' => 'Issued'];
    }

    public function movement(Request $r)
    {
        $this->warehouse();
        $d = $r->validate(['material_id' => 'required|exists:materials,id', 'type' => ['required', Rule::in(['in', 'out'])], 'quantity' => 'required|numeric|min:0.01|max:9999999']);
        DB::transaction(function () use ($d) {
            $m = DB::table('materials')->where('id', $d['material_id'])->lockForUpdate()->first();
            if ($d['type'] === 'out') abort_if($m->stock - $m->reserved < $d['quantity'], 422, 'Insufficient available stock');
            DB::table('materials')->where('id', $m->id)->{$d['type'] === 'in' ? 'increment' : 'decrement'}('stock', $d['quantity']);
            DB::table('movements')->insert($d + ['user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        });
        $this->log('stock_'.$d['type'], $d);

        return ['message' => 'Stock updated'];
    }

    // -------------------------------------------------------------- documents

    public function upload(Request $r)
    {
        $this->warehouse();
        $d = $r->validate(['material_id' => 'required|exists:materials,id', 'file' => 'required|file|mimes:pdf|mimetypes:application/pdf|max:10240']);
        $f = $d['file'];

        // Content check: a real PDF starts with "%PDF-". Extension / client MIME alone are not trusted.
        $h = fopen($f->getRealPath(), 'rb');
        $magic = $h ? fread($h, 5) : '';
        if ($h) fclose($h);
        if ($magic !== '%PDF-') {
            throw ValidationException::withMessages(['file' => 'The file is not a valid PDF.']);
        }

        // Store under a random server-side name; keep only a sanitised display name.
        $display = preg_replace('/[^\w .()\-]/u', '_', basename(str_replace('\\', '/', $f->getClientOriginalName())));
        $display = Str::limit($display, 120, '');
        if (! Str::endsWith(Str::lower($display), '.pdf')) $display .= '.pdf';
        $path = $f->storeAs('sds', Str::uuid()->toString().'.pdf', 'local');

        $id = DB::table('documents')->insertGetId(['material_id' => $d['material_id'], 'name' => $display, 'path' => $path, 'user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        $this->log('sds_uploaded', ['id' => $id]);

        return DB::table('documents')->where('id', $id)->first(self::DOCUMENT_COLUMNS);
    }

    public function download(int $id)
    {
        $this->warehouse();
        $doc = DB::table('documents')->find($id);
        abort_unless($doc && Storage::disk('local')->exists($doc->path), 404);
        $this->log('sds_downloaded', ['id' => $id]);

        return Storage::disk('local')->download($doc->path, $doc->name, ['Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function removeDocument(int $id)
    {
        $this->warehouse();
        $doc = DB::table('documents')->find($id);
        abort_unless($doc, 404);
        Storage::disk('local')->delete($doc->path);
        DB::table('documents')->where('id', $id)->delete();
        $this->log('sds_deleted', ['id' => $id]);

        return ['message' => 'Deleted'];
    }

    // ---------------------------------------------------------------- reports

    public function report(Request $r)
    {
        $this->allow('admin', 'warehouse');
        $d = $r->validate(['type' => ['nullable', Rule::in(['inventory', 'movements'])], 'search' => 'nullable|string|max:120', 'low' => 'nullable|boolean', 'from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from']);
        $type = $d['type'] ?? 'inventory';

        if ($type === 'movements') {
            $q = DB::table('movements')->join('materials', 'materials.id', '=', 'movements.material_id')->join('users', 'users.id', '=', 'movements.user_id')
                ->select('movements.created_at', 'materials.sku', 'materials.name as material', 'movements.type', 'movements.quantity', 'movements.reference', 'users.name as actor');
            if (! empty($d['from'])) $q->whereDate('movements.created_at', '>=', $d['from']);
            if (! empty($d['to'])) $q->whereDate('movements.created_at', '<=', $d['to']);
            if (! empty($d['search'])) $q->where('materials.name', 'ilike', $this->like($d['search']));
            $headers = ['Date', 'SKU', 'Material', 'Type', 'Quantity', 'Reference', 'Actor'];
        } else {
            $q = DB::table('materials')->leftJoin('suppliers', 'suppliers.id', '=', 'materials.supplier_id')
                ->select('materials.sku', 'materials.name', 'materials.stock', 'materials.reserved', 'materials.reorder_level', 'suppliers.name as supplier');
            if (! empty($d['search'])) $q->where('materials.name', 'ilike', $this->like($d['search']));
            if (! empty($d['low'])) $q->whereColumn('materials.stock', '<=', 'materials.reorder_level');
            $headers = ['SKU', 'Material', 'Stock', 'Reserved', 'Reorder', 'Supplier'];
        }

        $this->log('report_exported', ['type' => $type]);
        $filename = $type === 'movements' ? 'movement.csv' : 'inventory.csv';
        $response = response()->streamDownload(function () use ($q, $headers) {
            $o = fopen('php://output', 'w');
            fputcsv($o, $headers);
            foreach ($q->get() as $row) fputcsv($o, array_map(fn ($v) => $this->csvSafe($v), (array) $row));
            fclose($o);
        }, $filename);
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');

        return $response;
    }
}

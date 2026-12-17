<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class TrainingController extends Controller
{
    private function lab()
    {
        return DB::connection('training');
    }

    private function requireAny(array $roles): void
    {
        $user = auth()->user();
        abort_unless($user && $user->active && in_array($user->role, $roles, true), 403);
    }

    private function adminOnly(): void
    {
        $this->requireAny(['admin']);
    }

    private function audit(string $caseKey, string $event, array $details = []): void
    {
        $this->lab()->table('training_audits')->insert([
            'case_key' => $caseKey,
            'actor_id' => auth()->id(),
            'event' => $event,
            'details' => json_encode($details),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function likePattern(string $value): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value).'%';
    }

    private function safeFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]+/', '', $name) ?? '';
        return $name !== '' ? $name : 'document.pdf';
    }

    public function run(Request $r, string $case)
    {
        if ($case === 'authentication') {
            return $this->authenticate($r);
        }
        abort_unless(auth()->check(), 401);
        $this->requireAny(['admin', 'warehouse', 'requester']);
        return match ($case) {
            'report' => $this->report($r),
            'supplier' => $this->supplier($r),
            'request' => $this->requestDetail($r),
            'privilege' => $this->privilege($r),
            'upload' => $this->upload($r),
            'workflow' => $this->workflow($r),
            'material' => $this->material($r),
            'race' => $this->reserve($r),
            'logging' => $this->logging($r),
            'reset' => $this->reset(),
            default => abort(404),
        };
    }

    private function report(Request $r)
    {
        $this->requireAny(['admin', 'warehouse']);
        $d = $r->validate(['search' => 'nullable|string|max:150']);
        $search = $d['search'] ?? '';
        $rows = $this->lab()->table('training_lab')
            ->where('case_key', 'report')
            ->where('name', 'like', $this->likePattern($search))
            ->select('id', 'name', 'stock')
            ->get();
        return ['records' => $rows, 'count' => count($rows)];
    }

    private function supplier(Request $r)
    {
        $this->adminOnly();
        $d = $r->validate(['content' => 'required|string|max:2000']);
        $row = $this->lab()->table('training_lab')->where('case_key', 'supplier')->orderBy('id')->first();
        abort_unless($row, 404);
        $this->lab()->table('training_lab')->where('id', $row->id)->update(['content' => $d['content'], 'updated_at' => now()]);
        $this->audit('supplier', 'supplier_updated', ['id' => $row->id]);
        return ['id' => $row->id, 'name' => $row->name, 'content' => $d['content']];
    }

    private function requestDetail(Request $r)
    {
        $d = $r->validate(['id' => 'required|integer']);
        $row = $this->lab()->table('training_lab')->where('case_key', 'request')->where('id', $d['id'])->first();
        abort_unless($row, 404);
        $user = auth()->user();
        if ($user->role === 'requester') {
            abort_unless((int) $row->owner_id === (int) $user->id, 403);
        } elseif ($user->role === 'warehouse') {
            abort_unless(in_array($row->status, ['approved', 'issued'], true), 403);
        }
        return ['id' => $row->id, 'name' => $row->name, 'content' => $row->content, 'status' => $row->status, 'owner_id' => $row->owner_id];
    }

    private function privilege(Request $r)
    {
        $this->adminOnly();
        $d = $r->validate([
            'id' => 'required|integer',
            'role' => ['required', Rule::in(['admin', 'warehouse', 'requester'])],
        ]);
        $row = $this->lab()->table('training_lab')->where('case_key', 'privilege')->where('id', $d['id'])->first();
        abort_unless($row, 404);
        $this->lab()->table('training_lab')->where('id', $row->id)->update(['role' => $d['role'], 'updated_at' => now()]);
        $this->audit('privilege', 'role_updated', ['id' => $row->id, 'role' => $d['role']]);
        return ['id' => $row->id, 'name' => $row->name, 'role' => $d['role']];
    }

    private function upload(Request $r)
    {
        $this->requireAny(['warehouse']);
        $d = $r->validate(['file' => 'required|file|mimes:pdf|extensions:pdf|max:10240']);
        $file = $d['file'];
        $path = $file->store('training-lab', 'local');
        $this->audit('upload', 'file_uploaded', ['path' => $path]);
        return [
            'name' => $this->safeFilename($file->getClientOriginalName()),
            'stored' => Storage::disk('local')->exists($path),
            'mime' => $file->getMimeType(),
        ];
    }

    private function authenticate(Request $r)
    {
        $d = $r->validate([
            'email' => 'required|email',
            'password' => 'required|string|max:150',
        ]);
        $row = $this->lab()->table('training_lab')->where('case_key', 'authentication')->first();
        $ok = $row
            && $d['email'] === 'training@cism.local'
            && is_string($row->password_hash)
            && $row->password_hash !== ''
            && Hash::check($d['password'], $row->password_hash);
        $this->lab()->table('training_audits')->insert([
            'case_key' => 'authentication',
            'actor_id' => null,
            'event' => $ok ? 'authentication_success' : 'authentication_failed',
            'details' => json_encode(['email' => $d['email']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return response()->json([
            'authenticated' => $ok,
            'session' => $ok ? 'training-session-only' : null,
        ], $ok ? 200 : 401);
    }

    private function workflow(Request $r)
    {
        $this->adminOnly();
        $d = $r->validate(['id' => 'required|integer']);
        $updated = DB::connection('training')->transaction(function () use ($d) {
            $row = $this->lab()->table('training_lab')->where('case_key', 'workflow')->where('id', $d['id'])->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_unless($row->status === 'pending', 409);
            abort_if($row->stock - $row->reserved < $row->quantity, 422, 'Insufficient available stock');
            $this->lab()->table('training_lab')->where('id', $row->id)->update([
                'status' => 'approved',
                'reserved' => $row->reserved + $row->quantity,
                'updated_at' => now(),
            ]);
            $this->audit('workflow', 'request_approved', ['id' => $row->id]);
            return $this->lab()->table('training_lab')->find($row->id);
        });
        return ['status' => $updated->status, 'reserved' => $updated->reserved];
    }

    private function material(Request $r)
    {
        $this->requireAny(['admin', 'warehouse']);
        $d = $r->validate([
            'id' => 'required|integer',
            'name' => 'nullable|string|max:120',
            'stock' => 'nullable|numeric|min:0',
            'reserved' => 'nullable|numeric|min:0',
        ]);
        $updated = DB::connection('training')->transaction(function () use ($d) {
            $row = $this->lab()->table('training_lab')->where('case_key', 'material')->where('id', $d['id'])->lockForUpdate()->first();
            abort_unless($row, 404);
            $update = array_intersect_key($d, array_flip(['name', 'stock', 'reserved']));
            $stock = array_key_exists('stock', $update) ? (float) $update['stock'] : (float) $row->stock;
            $reserved = array_key_exists('reserved', $update) ? (float) $update['reserved'] : (float) $row->reserved;
            abort_if($stock < $reserved, 422, 'Stock cannot be lower than reserved');
            $this->lab()->table('training_lab')->where('id', $row->id)->update($update + ['updated_at' => now()]);
            return $this->lab()->table('training_lab')->find($row->id);
        });
        $this->audit('material', 'material_updated', ['id' => $updated->id]);
        return ['id' => $updated->id, 'name' => $updated->name, 'stock' => $updated->stock, 'reserved' => $updated->reserved];
    }

    private function reserve(Request $r)
    {
        $this->requireAny(['admin', 'warehouse']);
        $d = $r->validate(['quantity' => 'required|numeric|min:0.01|max:1000']);
        $updated = DB::connection('training')->transaction(function () use ($d) {
            $row = $this->lab()->table('training_lab')->where('case_key', 'race')->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if($row->stock - $row->reserved < $d['quantity'], 422, 'Insufficient available stock');
            $this->lab()->table('training_lab')->where('id', $row->id)->increment('reserved', $d['quantity']);
            $fresh = $this->lab()->table('training_lab')->find($row->id);
            $this->audit('race', 'stock_reserved', ['id' => $row->id, 'quantity' => $d['quantity']]);
            return $fresh;
        });
        return ['reserved' => (float) $updated->reserved, 'stock' => (float) $updated->stock];
    }

    private function logging(Request $r)
    {
        $this->requireAny(['admin', 'warehouse']);
        $d = $r->validate(['event' => 'required|string|max:80']);
        $this->audit('logging', $d['event'], ['recorded_by' => auth()->id()]);
        return [
            'recorded' => $this->lab()->table('training_audits')->where('case_key', 'logging')->count(),
            'event' => $d['event'],
        ];
    }

    public function reset()
    {
        $this->adminOnly();
        Storage::disk('local')->deleteDirectory('training-lab');
        $this->lab()->table('training_lab')->where('case_key', 'supplier')->update(['content' => 'Approved supplier dummy text']);
        $this->lab()->table('training_lab')->where('case_key', 'privilege')->update(['role' => 'requester']);
        $this->lab()->table('training_lab')->where('case_key', 'material')->update(['name' => 'Training Solvent', 'stock' => 20, 'reserved' => 0]);
        $this->lab()->table('training_lab')->where('case_key', 'workflow')->update(['stock' => 4, 'reserved' => 0, 'quantity' => 6, 'status' => 'pending']);
        $this->lab()->table('training_lab')->where('case_key', 'race')->update(['stock' => 10, 'reserved' => 0]);
        $this->lab()->table('training_audits')->where('case_key', 'logging')->delete();
        return ['message' => 'Training records reset'];
    }
}

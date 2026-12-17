<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Practice fixtures stored in the isolated "training" database.
 * Every case enforces authentication, role/ownership checks, validated input,
 * parameterised queries, and row locks for stock changes.
 */
class TrainingController extends Controller
{
    private function lab() { return DB::connection('training'); }

    private function allow(string ...$roles): void
    {
        $user = auth()->user();
        if (! $user || ! in_array($user->role, $roles, true)) {
            $this->audit('access_denied', ['path' => request()->path()]);
            abort(403, 'Forbidden');
        }
    }

    private function audit(string $event, array $details = [], string $case = 'security'): void
    {
        $this->lab()->table('training_audits')->insert(['case_key' => $case, 'actor_id' => auth()->id(), 'event' => $event, 'details' => json_encode($details), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Rows of a case the caller may touch: admin sees all, everyone else only rows they own. Unknown or foreign rows -> 404. */
    private function ownedRow(string $case, ?int $id = null, bool $lock = false)
    {
        $q = $this->lab()->table('training_lab')->where('case_key', $case);
        if ($id !== null) $q->where('id', $id);
        if (auth()->user()->role !== 'admin') $q->where('owner_id', auth()->id());
        if ($lock) $q->lockForUpdate();
        $row = $q->orderBy('id')->first();
        abort_unless($row, 404);

        return $row;
    }

    public function run(Request $r, string $case)
    {
        if ($case === 'authentication') return $this->authenticate($r);
        abort_unless(auth()->check(), 401);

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

    /** SQL injection fix: no string interpolation; value is bound and LIKE wildcards are escaped. */
    private function report(Request $r)
    {
        $this->allow('admin', 'warehouse');
        $d = $r->validate(['search' => 'nullable|string|max:150']);
        $search = $d['search'] ?? '';
        $rows = $this->lab()->table('training_lab')->select('id', 'name', 'stock')
            ->where('case_key', 'report')
            ->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%')
            ->get();

        return ['records' => $rows, 'count' => $rows->count()];
    }

    /** Stored-content fix: only the owner (or admin) may edit; HTML is stripped. */
    private function supplier(Request $r)
    {
        $d = $r->validate(['id' => 'nullable|integer', 'content' => 'required|string|max:2000']);
        $row = $this->ownedRow('supplier', $d['id'] ?? null);
        $content = trim(strip_tags($d['content']));
        $this->lab()->table('training_lab')->where('id', $row->id)->update(['content' => $content, 'updated_at' => now()]);
        $this->audit('supplier_note_updated', ['id' => $row->id]);

        return ['id' => $row->id, 'name' => $row->name, 'content' => $content];
    }

    /** IDOR fix: object-level ownership check (foreign rows answer 404). */
    private function requestDetail(Request $r)
    {
        $d = $r->validate(['id' => 'required|integer']);
        $row = $this->ownedRow('request', (int) $d['id']);

        return ['id' => $row->id, 'name' => $row->name, 'content' => $row->content, 'status' => $row->status, 'owner_id' => $row->owner_id];
    }

    /** Privilege-escalation fix: admin only, audited. */
    private function privilege(Request $r)
    {
        $this->allow('admin');
        $d = $r->validate(['id' => 'required|integer', 'role' => ['required', Rule::in(['admin', 'warehouse', 'requester'])]]);
        $row = $this->lab()->table('training_lab')->where('case_key', 'privilege')->where('id', $d['id'])->first();
        abort_unless($row, 404);
        $this->lab()->table('training_lab')->where('id', $row->id)->update(['role' => $d['role'], 'updated_at' => now()]);
        $this->audit('role_changed', ['id' => $row->id, 'from' => $row->role, 'to' => $d['role']]);

        return ['id' => $row->id, 'name' => $row->name, 'role' => $d['role']];
    }

    /** Upload fix: PDF only (extension, MIME and magic bytes), random server-side name. */
    private function upload(Request $r)
    {
        $d = $r->validate(['file' => 'required|file|mimes:pdf|mimetypes:application/pdf|max:10240']);
        $file = $d['file'];
        $h = fopen($file->getRealPath(), 'rb');
        $magic = $h ? fread($h, 5) : '';
        if ($h) fclose($h);
        if ($magic !== '%PDF-') {
            throw ValidationException::withMessages(['file' => 'The file is not a valid PDF.']);
        }
        $path = $file->storeAs('training-lab', Str::uuid()->toString().'.pdf', 'local');

        return ['name' => Str::limit(preg_replace('/[^\w .()\-]/u', '_', basename(str_replace('\\', '/', $file->getClientOriginalName()))), 120, ''), 'stored' => Storage::disk('local')->exists($path), 'mime' => 'application/pdf'];
    }

    /** Authentication-bypass fix: the password is actually verified (constant-time, hashed). */
    private function authenticate(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:190', 'password' => 'required|string|max:150']);
        $row = $this->lab()->table('training_lab')->where('case_key', 'authentication')->where('name', 'Training Account')->first();
        $hash = $row->password_hash ?? null;
        $passwordOk = $hash ? Hash::check($d['password'], $hash) : (bool) Hash::make($d['password']) && false;
        $ok = hash_equals('training@cism.local', Str::lower($d['email'])) && $passwordOk;

        return response()->json(['authenticated' => $ok], $ok ? 200 : 401);
    }

    /** Workflow fix: admin only, only from "pending", must have enough free stock, atomic. */
    private function workflow(Request $r)
    {
        $this->allow('admin');
        $d = $r->validate(['id' => 'required|integer']);

        $result = $this->lab()->transaction(function () use ($d) {
            $row = $this->lab()->table('training_lab')->where('case_key', 'workflow')->where('id', $d['id'])->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_unless($row->status === 'pending', 409, 'Request is no longer pending');
            abort_if($row->stock - $row->reserved < $row->quantity, 422, 'Insufficient available stock');
            $reserved = (float) $row->reserved + (float) $row->quantity;
            $this->lab()->table('training_lab')->where('id', $row->id)->update(['status' => 'approved', 'reserved' => $reserved, 'updated_at' => now()]);

            return ['id' => $row->id, 'status' => 'approved', 'reserved' => $reserved];
        });
        $this->audit('workflow_approved', ['id' => $result['id']]);

        return ['status' => $result['status'], 'reserved' => $result['reserved']];
    }

    /** Mass-assignment fix: warehouse/admin only; "reserved" is server-controlled; stock may not drop below reserved. */
    private function material(Request $r)
    {
        $this->allow('admin', 'warehouse');
        $d = $r->validate(['id' => 'required|integer', 'name' => 'nullable|string|max:120', 'stock' => 'nullable|numeric|min:0|max:9999999999']);

        $updated = $this->lab()->transaction(function () use ($d) {
            $row = $this->lab()->table('training_lab')->where('case_key', 'material')->where('id', $d['id'])->lockForUpdate()->first();
            abort_unless($row, 404);
            if (isset($d['stock'])) abort_if($d['stock'] < $row->reserved, 422, 'Stock cannot be lower than reserved quantity');
            $this->lab()->table('training_lab')->where('id', $row->id)->update(array_intersect_key($d, array_flip(['name', 'stock'])) + ['updated_at' => now()]);

            return $this->lab()->table('training_lab')->find($row->id);
        });
        $this->audit('material_updated', ['id' => $updated->id, 'stock' => $updated->stock]);

        return ['id' => $updated->id, 'name' => $updated->name, 'stock' => $updated->stock, 'reserved' => $updated->reserved];
    }

    /** Race-condition fix: check + update in one transaction under a row lock. */
    private function reserve(Request $r)
    {
        $d = $r->validate(['quantity' => 'required|numeric|min:0.01|max:1000']);

        return $this->lab()->transaction(function () use ($d) {
            $row = $this->lab()->table('training_lab')->where('case_key', 'race')->orderBy('id')->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if($row->stock - $row->reserved < $d['quantity'], 422, 'Insufficient available stock');
            $reserved = (float) $row->reserved + (float) $d['quantity'];
            $this->lab()->table('training_lab')->where('id', $row->id)->update(['reserved' => $reserved, 'updated_at' => now()]);

            return ['reserved' => $reserved, 'stock' => (float) $row->stock];
        });
    }

    /** Logging fix: the event is really recorded (actor, time, validated name). */
    private function logging(Request $r)
    {
        $d = $r->validate(['event' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9_.:\- ]+$/']]);
        $this->audit($d['event'], [], 'logging');

        return ['recorded' => $this->lab()->table('training_audits')->where('case_key', 'logging')->count(), 'event' => $d['event']];
    }

    public function reset()
    {
        $this->allow('admin');
        Storage::disk('local')->deleteDirectory('training-lab');
        $this->lab()->table('training_lab')->where('case_key', 'supplier')->update(['content' => 'Approved supplier dummy text']);
        $this->lab()->table('training_lab')->where('case_key', 'privilege')->update(['role' => 'requester']);
        $this->lab()->table('training_lab')->where('case_key', 'material')->update(['name' => 'Training Solvent', 'stock' => 20, 'reserved' => 0]);
        $this->lab()->table('training_lab')->where('case_key', 'workflow')->update(['stock' => 4, 'reserved' => 0, 'quantity' => 6, 'status' => 'pending']);
        $this->lab()->table('training_lab')->where('case_key', 'race')->update(['stock' => 10, 'reserved' => 0]);
        $this->lab()->table('training_audits')->where('case_key', 'logging')->delete();
        $this->audit('fixtures_reset');

        return ['message' => 'Training records reset'];
    }
}

<?php

namespace App\Http\Controllers\WasteExpiry;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\WasteExpiryRecord;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// Module 4, administrators only: the read-only audit trail of waste
// records (S4) and the deleted records that can still be restored (R3).
class WasteAuditController extends Controller
{
    public function index(Request $request)
    {
        $action = validator($request->only('action'), [
            'action' => [Rule::in(array_keys(AuditLog::ACTIONS))],
        ])->valid()['action'] ?? null;

        $entries = AuditLog::query()
            ->with('user:id,name')
            ->where('subject_type', WasteExpiryRecord::class)
            ->when($action, fn ($query) => $query->where('action', $action))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) config('waste.audit_per_page'))
            ->withQueryString();

        $deletedRecords = WasteExpiryRecord::onlyTrashed()
            ->with('creator:id,name')
            ->orderByDesc('deleted_at')
            ->take((int) config('waste.audit_deleted_limit'))
            ->get();

        return view('waste-expiry.audit', [
            'entries' => $entries,
            'deletedRecords' => $deletedRecords,
            'action' => $action,
            'restoreDays' => (int) config('waste.prune_after_days'),
        ]);
    }
}

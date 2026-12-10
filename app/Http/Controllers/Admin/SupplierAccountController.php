<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SupplierAccountRequest;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Supplier portal accounts (admin only). Each account is linked to exactly
// one supplier record and can be disabled without deleting its history.
class SupplierAccountController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->input('search'));

        $accounts = User::where('role', 'supplier')
            ->with(['supplier' => fn ($query) => $query->withCount([
                'purchases as awaiting_count' => fn ($orders) => $orders->awaitingApproval(),
                'purchases as approved_count' => fn ($orders) => $orders->where('approval_status', 'approved'),
                'purchases as rejected_count' => fn ($orders) => $orders->where('approval_status', 'rejected'),
            ])])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhereHas('supplier', fn ($supplier) => $supplier->where('name', 'like', "%{$search}%"));
                });
            })
            ->orderBy('name')
            ->paginate(10)
            ->withQueryString();

        $summary = [
            'accounts' => User::where('role', 'supplier')->count(),
            'active' => User::where('role', 'supplier')->where('is_active', true)->count(),
            'disabled' => User::where('role', 'supplier')->where('is_active', false)->count(),
            'withoutAccount' => Supplier::doesntHave('account')->count(),
        ];

        return view('admin.supplier-accounts.index', compact('accounts', 'summary', 'search'));
    }

    public function create(Request $request)
    {
        return view('admin.supplier-accounts.create', [
            'account' => new User(),
            'suppliers' => $this->supplierOptions(),
            'selectedSupplier' => $request->integer('supplier_id') ?: null,
        ]);
    }

    public function store(SupplierAccountRequest $request)
    {
        $data = $request->validated();

        $account = DB::transaction(function () use ($data) {
            $account = new User([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);

            $account->forceFill([
                'role' => 'supplier',
                'supplier_id' => $data['supplier_id'],
                'is_active' => true,
            ])->save();

            return $account;
        });

        return redirect()
            ->route('admin.supplier-accounts.index')
            ->with('success', "Supplier account created for {$account->name}. They can now sign in with {$account->email}.");
    }

    public function edit(User $account)
    {
        abort_unless($account->isSupplier(), 404);

        return view('admin.supplier-accounts.edit', [
            'account' => $account,
            'suppliers' => $this->supplierOptions($account),
            'selectedSupplier' => $account->supplier_id,
        ]);
    }

    // The request gives 404 for accounts that are not supplier accounts
    public function update(SupplierAccountRequest $request, User $account)
    {
        $data = $request->validated();

        $account->fill([
            'name' => $data['name'],
            'email' => $data['email'],
        ]);
        $account->supplier_id = $data['supplier_id'];

        // Change the password only if a new one was entered
        if (! empty($data['password'])) {
            $account->password = $data['password'];
        }

        $account->save();

        return redirect()
            ->route('admin.supplier-accounts.index')
            ->with('success', "Supplier account for {$account->name} updated.");
    }

    // Enable or disable sign-in. Disabled suppliers are signed out at once.
    public function updateStatus(Request $request, User $account)
    {
        abort_unless($account->isSupplier(), 404);

        $active = $request->boolean('active');
        $account->forceFill(['is_active' => $active])->save();

        if (! $active && config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $account->id)->delete();
        }

        return back()->with('success', $active
            ? "{$account->name} can sign in to the supplier portal again."
            : "{$account->name} has been disabled and can no longer sign in.");
    }

    // Suppliers with their current account (if any), for the link dropdown
    private function supplierOptions(?User $editing = null)
    {
        return Supplier::with('account:id,supplier_id,name')
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->each(function (Supplier $supplier) use ($editing) {
                $supplier->setAttribute('taken', $supplier->account && $supplier->account->id !== $editing?->id);
            });
    }
}

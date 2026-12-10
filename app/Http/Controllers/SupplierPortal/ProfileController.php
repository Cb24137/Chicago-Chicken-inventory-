<?php

namespace App\Http\Controllers\SupplierPortal;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

// My Profile: the supplier's company details and login account.
// Suppliers may update their own phone number and address; the company
// name, email and products supplied stay under Supplier Management.
class ProfileController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();

        return view('supplier-portal.profile', [
            'user' => $user,
            'supplier' => $user->supplier,
            'stats' => $user->supplier->approvalStats(),
        ]);
    }

    public function updateContact(Request $request)
    {
        $data = $request->validateWithBag('contact', [
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:1000'],
        ]);

        $request->user()->supplier->update($data);

        return redirect()
            ->route('supplier.profile')
            ->with('success', 'Your contact details have been updated.');
    }

    public function updatePassword(Request $request)
    {
        $data = $request->validateWithBag('password', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(8), 'different:current_password'],
        ], [
            'current_password.current_password' => 'Your current password is incorrect.',
            'password.different' => 'Choose a new password that is different from your current one.',
        ], [
            'current_password' => 'current password',
            'password' => 'new password',
        ]);

        // Hashed by the User model's "hashed" cast
        $request->user()->update(['password' => $data['password']]);

        return redirect()
            ->route('supplier.profile')
            ->with('success', 'Your password has been changed.');
    }
}

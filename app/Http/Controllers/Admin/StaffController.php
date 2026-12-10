<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StaffAccountRequest;
use App\Models\User;

// Administration: staff accounts (admin only)
class StaffController extends Controller
{
    // Display all staff members
    public function index()
    {
        $staff = User::where('role', 'staff')
            ->latest()
            ->paginate(10);

        return view('admin.staff.index', compact('staff'));
    }

    // Show create staff form
    public function create()
    {
        return view('admin.staff.create');
    }

    // Store new staff account
    public function store(StaffAccountRequest $request)
    {
        // New accounts receive staff role by default
        User::create($request->validated());

        return redirect()
            ->route('admin.staff.index')
            ->with('success', 'Staff account created successfully!');
    }

    // Show Edit Staff Form
    public function edit(User $staff)
    {
        abort_unless($staff->isStaff(), 404);

        return view('admin.staff.edit', compact('staff'));
    }

    // Update Staff Account (the request gives 404 for accounts that are not staff)
    public function update(StaffAccountRequest $request, User $staff)
    {
        $validated = $request->validated();

        $staff->name = $validated['name'];
        $staff->email = $validated['email'];

        // Change password only if entered
        if (!empty($validated['password'])) {
            $staff->password = $validated['password'];
        }

        $staff->save();

        return redirect()
            ->route('admin.staff.index')
            ->with('success', 'Staff updated successfully!');
    }

    // Delete Staff Account
    public function destroy(User $staff)
    {
        abort_unless($staff->isStaff(), 404);

        $staff->delete();

        return redirect()
            ->route('admin.staff.index')
            ->with('success', 'Staff deleted successfully!');
    }
}

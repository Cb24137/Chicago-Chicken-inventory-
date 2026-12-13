<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WasteExpiryRecord;
use Illuminate\Auth\Access\Response;

// Module 4 tactic S2 "authorize actors": one place that answers "may this
// user do this to this waste record?" for every route.
//
//   Supplier       - no access to waste data
//   Staff          - view and create; edit or delete only their own record
//                    within config('waste.edit_window_hours') hours
//   Administrator  - everything, including restoring deleted records
class WasteExpiryRecordPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isInternal($user);
    }

    public function view(User $user, WasteExpiryRecord $record): bool
    {
        return $this->isInternal($user);
    }

    public function create(User $user): bool
    {
        return $this->isInternal($user);
    }

    public function update(User $user, WasteExpiryRecord $record): Response
    {
        if (! $this->isInternal($user)) {
            return Response::deny('Waste records are only available to Chicago Chicken City staff.');
        }

        if ($user->isAdmin() || $this->isOwnRecentRecord($user, $record)) {
            return Response::allow();
        }

        $hours = (int) config('waste.edit_window_hours');

        return Response::deny("Staff can change only the waste records they recorded themselves, within {$hours} hours. Please ask an administrator.");
    }

    public function delete(User $user, WasteExpiryRecord $record): Response
    {
        return $this->update($user, $record);
    }

    // Administrators can restore any deleted record. The staff member who
    // recorded it can undo their delete for a few minutes (tactic U1).
    public function restore(User $user, WasteExpiryRecord $record): Response
    {
        if (! $this->isInternal($user)) {
            return Response::deny('Waste records are only available to Chicago Chicken City staff.');
        }

        $minutes = (int) config('waste.undo_window_minutes');

        $ownRecentDelete = $record->created_by !== null
            && (int) $record->created_by === (int) $user->id
            && $record->deleted_at !== null
            && $record->deleted_at->gt(now()->subMinutes($minutes));

        return $user->isAdmin() || $ownRecentDelete
            ? Response::allow()
            : Response::deny("A deleted waste record can be restored by the person who recorded it within {$minutes} minutes. After that, please ask an administrator.");
    }

    // Records are purged only by the scheduled clean-up, never from a page
    public function forceDelete(User $user, WasteExpiryRecord $record): bool
    {
        return false;
    }

    private function isInternal(User $user): bool
    {
        return $user->is_active && in_array($user->role, User::INTERNAL_ROLES, true);
    }

    private function isOwnRecentRecord(User $user, WasteExpiryRecord $record): bool
    {
        return $record->created_by !== null
            && (int) $record->created_by === (int) $user->id
            && $record->created_at !== null
            && $record->created_at->gt(now()->subHours((int) config('waste.edit_window_hours')));
    }
}

<?php

namespace App\Observers;

use App\Models\ActivityLog;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\StorageLocation;
use App\Models\Supplier;
use App\Models\WasteExpiryRecord;
use App\Support\Quiet;
use Illuminate\Database\Eloquent\Model;

// Records create, update and delete actions from all four
// inventory modules for the dashboard's "Recent Activity" list.
class ActivityObserver
{
    public function created(Model $model): void
    {
        $this->log($model, 'created', 'Added');
    }

    public function updated(Model $model): void
    {
        $changed = array_diff(
            array_keys($model->getChanges()),
            ['created_at', 'updated_at', 'received_at', 'expiry_alert_sent_at']
        );

        if ($changed === []) {
            return;
        }

        // Taking a storage location into or out of use gets its own entry
        if ($model instanceof StorageLocation && in_array('is_active', $changed, true)) {
            $action = $model->is_active ? 'activated' : 'deactivated';
            $this->log($model, $action, ucfirst($action), array_values(array_diff($changed, ['is_active'])), 'also updated');

            return;
        }

        $this->log($model, 'updated', 'Updated', $changed);
    }

    public function deleted(Model $model): void
    {
        $this->log($model, 'deleted', 'Deleted');
    }

    private function log(Model $model, string $action, string $verb, array $changedFields = [], ?string $fieldsLabel = null): void
    {
        if (Quiet::active()) {
            return;
        }

        [$module, $subject] = match (true) {
            $model instanceof InventoryItem => ['inventory', "inventory item “{$model->item_name}”"],
            $model instanceof Supplier => ['supplier', "supplier “{$model->name}”"],
            // The order's items are saved after the order itself, so the supplier is named instead
            $model instanceof Purchase => ['purchase', "purchase order {$model->po_number}" . ($model->supplier ? " from {$model->supplier->name}" : '')],
            $model instanceof StorageLocation => ['storage', "storage location “{$model->name}”"],
            $model instanceof WasteExpiryRecord => ['waste', "waste record for “{$model->item_name}”"],
        };

        $description = "{$verb} {$subject}";

        if ($changedFields !== []) {
            $fields = implode(', ', array_map(
                fn ($field) => str_replace('_', ' ', $field),
                $changedFields
            ));

            // "Updated …: name" or "Deactivated … (also updated name)"
            $description .= $fieldsLabel ? " ({$fieldsLabel} {$fields})" : ": {$fields}";
        }

        ActivityLog::record($module, $action, $model, $description);
    }
}

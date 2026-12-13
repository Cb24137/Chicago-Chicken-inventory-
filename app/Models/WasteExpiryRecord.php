<?php

namespace App\Models;

use App\Enums\WasteReason;
use App\Services\WasteExpiry\WasteSummaryService;
use App\Support\Quiet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\SoftDeletes;

// Module 4: one wasted, expired, spoiled or damaged item.
// R3: deleting only sets deleted_at, so a record can be restored; deleted
// records are purged after config('waste.prune_after_days') days.
class WasteExpiryRecord extends Model
{
    use HasFactory;
    use SoftDeletes;
    use Prunable {
        prune as private purge;
    }

    // Fields the audit trail records before and after every change (S4)
    public const AUDITED = [
        'item_name', 'quantity', 'unit', 'reason', 'expiry_date',
        'record_date', 'description', 'inventory_item_id',
    ];

    // created_by is never mass assigned from a form: it is set from the
    // signed-in user (see booted() and WasteRecordService)
    protected $fillable = [
        'item_name',
        'quantity',
        'unit',
        'reason',
        'expiry_date',
        'record_date',
        'description',
        'inventory_item_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'expiry_date' => 'date',
            'record_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        // Every record is attributable, whichever code path creates it
        static::creating(function (self $record) {
            $record->created_by ??= auth()->id();
        });

        // P2: the cached summary counts are thrown away after any committed
        // change, so the cards never show counts older than the data
        $forgetSummary = fn () => app(WasteSummaryService::class)->forgetAfterCommit();

        static::saved($forgetSummary);
        static::deleted($forgetSummary);
        static::restored($forgetSummary);
    }

    // The staff member who recorded the waste
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // The Module 1 item with the same name, when there is one
    public function inventoryItem()
    {
        return $this->belongsTo(InventoryItem::class);
    }

    // Records whose expiry date is before the given day. Compares the
    // column itself (no date function around it) so the index is used (P1).
    public function scopeExpiredBefore(Builder $query, string $date): Builder
    {
        return $query->where('expiry_date', '<', $date);
    }

    public function reasonLabel(): string
    {
        return WasteReason::labelFor($this->reason);
    }

    public function reasonTone(): string
    {
        return WasteReason::toneFor($this->reason);
    }

    // "Chicken Breast - 2 kg", used in confirmations and undo messages
    public function summaryLine(): string
    {
        return "{$this->item_name} - " . (float) $this->quantity . " {$this->unit}";
    }

    // Plain values of the audited fields, for the audit trail
    public function snapshot(): array
    {
        return [
            'item_name' => $this->item_name,
            'quantity' => $this->quantity === null ? null : number_format((float) $this->quantity, 2, '.', ''),
            'unit' => $this->unit,
            'reason' => $this->reason,
            'expiry_date' => $this->expiry_date?->toDateString(),
            'record_date' => $this->record_date?->toDateString(),
            'description' => $this->description,
            'inventory_item_id' => $this->inventory_item_id,
        ];
    }

    // R3: deleted records that are past the restore period
    public function prunable(): Builder
    {
        return static::onlyTrashed()
            ->where('deleted_at', '<=', now()->subDays((int) config('waste.prune_after_days')));
    }

    // The automatic purge is housekeeping, not something a staff member
    // did, so it adds nothing to the dashboard's activity feed
    public function prune()
    {
        return Quiet::run(fn () => $this->purge());
    }
}

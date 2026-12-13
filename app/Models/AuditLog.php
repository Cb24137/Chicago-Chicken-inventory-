<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

// Module 4 tactic S4 "audit": an insert-only trail of every permitted and
// denied action on waste records. Entries cannot be changed or removed by
// the application, so they can be used as evidence.
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    public const ACTIONS = [
        'created' => 'Created',
        'updated' => 'Updated',
        'deleted' => 'Deleted',
        'restored' => 'Restored',
        'denied' => 'Denied',
    ];

    protected $fillable = [
        'user_id',
        'role',
        'action',
        'subject_type',
        'subject_id',
        'before',
        'after',
        'ip_address',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit entries cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Audit entries cannot be deleted.'));
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Save one audit entry. Called inside the same database transaction as
    // the change it describes, so a change never exists without its entry.
    public static function record(
        ?User $user,
        string $action,
        string $subjectType,
        int|string|null $subjectId,
        ?array $before = null,
        ?array $after = null,
        ?string $description = null,
    ): self {
        return static::create([
            'user_id' => $user?->getKey(),
            'role' => $user?->role,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => is_numeric($subjectId) ? (int) $subjectId : null,
            'before' => $before,
            'after' => $after,
            'ip_address' => request()?->ip(),
            'description' => $description === null ? null : Str::limit($description, 250),
        ]);
    }

    public function actionLabel(): string
    {
        return self::ACTIONS[$this->action] ?? ucfirst($this->action);
    }

    // Fields whose value differs between "before" and "after"
    public function changedFields(): array
    {
        $before = $this->before ?? [];
        $after = $this->after ?? [];

        return array_values(array_filter(
            array_unique(array_merge(array_keys($before), array_keys($after))),
            fn ($field) => ($before[$field] ?? null) !== ($after[$field] ?? null)
        ));
    }
}

<?php

namespace App\Enums;

// Module 4: the single source of waste reasons (tactic M2 "encapsulate").
// Validation, the reason drop-downs, the list filter, the badges and the
// summary cards all read this enum, so a new reason is one new case here.
enum WasteReason: string
{
    case Expired = 'expired';
    case Spoiled = 'spoiled';
    case Damaged = 'damaged';
    case Other = 'other';

    // Text shown in forms, filters, tables and reports
    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }

    // Badge colour in the record table and on the details page
    public function tone(): string
    {
        return match ($this) {
            self::Expired => 'is-danger',
            self::Other => 'is-neutral',
            default => 'is-warning',
        };
    }

    // Title of this reason's summary card on the list page, or null when
    // the reason has no card. ("Expired items" is counted by expiry date,
    // not by this reason, so Expired has no reason card of its own.)
    public function summaryLabel(): ?string
    {
        return match ($this) {
            self::Expired, self::Other => null,
            default => $this->label() . ' records',
        };
    }

    public function summaryIcon(): string
    {
        return match ($this) {
            self::Spoiled => 'alert',
            default => 'inventory',
        };
    }

    // ['expired' => 'Expired', ...] for drop-downs
    public static function options(): array
    {
        return array_column(
            array_map(fn (self $reason) => [$reason->value, $reason->label()], self::cases()),
            1,
            0
        );
    }

    // ['expired', 'spoiled', ...]
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    // Reasons that have a summary card
    public static function summarised(): array
    {
        return array_values(array_filter(self::cases(), fn (self $reason) => $reason->summaryLabel() !== null));
    }

    // Label for a stored value, including values no longer in the list
    public static function labelFor(?string $value): string
    {
        return self::tryFrom((string) $value)?->label() ?? ucfirst((string) $value);
    }

    public static function toneFor(?string $value): string
    {
        return self::tryFrom((string) $value)?->tone() ?? 'is-neutral';
    }
}

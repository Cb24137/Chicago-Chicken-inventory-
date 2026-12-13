<?php

// Module 4 (Waste & Expiry) settings.
// Tactic M3 "defer binding": operational values live here and can be
// changed per deployment from .env, without touching code or tests.

return [

    // Units a waste record may use (allow-list enforced on the server, S3)
    'units' => ['kg', 'g', 'litre', 'ml', 'pcs', 'pack', 'bottle', 'box'],

    // Waste unit => [inventory unit, multiplier], used when a waste record
    // is linked to an inventory item that is measured in kg, litre or pcs
    'unit_conversions' => [
        'kg' => ['kg', 1],
        'g' => ['kg', 0.001],
        'litre' => ['litre', 1],
        'ml' => ['litre', 0.001],
        'pcs' => ['pcs', 1],
    ],

    // Largest quantity one record may hold (S3 sanity check)
    'max_quantity' => 99999.99,

    // List page size, and the most a request may ask for (P3)
    'per_page' => (int) env('WASTE_PER_PAGE', 10),
    'max_per_page' => (int) env('WASTE_MAX_PER_PAGE', 50),

    // Rows on one page of the administrator's audit trail, and how many
    // deleted records that page lists
    'audit_per_page' => (int) env('WASTE_AUDIT_PER_PAGE', 20),
    'audit_deleted_limit' => (int) env('WASTE_AUDIT_DELETED_LIMIT', 50),

    // Shortest search text that is sent to the database (P3)
    'search_min_length' => 2,

    // Minutes the four summary counts are kept in the cache (P2)
    'summary_ttl' => (int) env('WASTE_SUMMARY_TTL', 10),

    // Hours a staff member may still edit or delete their own record (S2)
    'edit_window_hours' => (int) env('WASTE_EDIT_WINDOW_HOURS', 24),

    // Minutes a staff member may undo their own delete (U1)
    'undo_window_minutes' => (int) env('WASTE_UNDO_WINDOW_MINUTES', 10),

    // Days a deleted record stays restorable before it is purged (R3)
    'prune_after_days' => (int) env('WASTE_PRUNE_AFTER_DAYS', 30),

    // Deduct wasted quantity from the linked inventory item's stock inside
    // the same transaction (R2). Off until agreed with the Module 1 owner.
    'deduct_stock' => (bool) env('WASTE_DEDUCT_STOCK', false),

    // Nightly database backup (R3): "php artisan waste:backup"
    'backup' => [
        // Whether the scheduler runs waste:backup every night at 02:30. On by
        // default (XAMPP). Set WASTE_BACKUP_ENABLED=false where the database
        // host already backs up MySQL (Railway-managed backups), because a
        // container's own disk is temporary. Running the command by hand
        // still works either way.
        'enabled' => (bool) env('WASTE_BACKUP_ENABLED', true),
        'mysqldump' => env('WASTE_MYSQLDUMP_PATH', 'C:\\xampp\\mysql\\bin\\mysqldump.exe'),
        'keep' => (int) env('WASTE_BACKUPS_TO_KEEP', 7),
    ],

];

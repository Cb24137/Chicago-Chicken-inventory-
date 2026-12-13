<?php

namespace App\Services\Storage;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Module 3: backup, checkpoint and restore of the storage records.
 *
 * A backup is one JSON file holding every row of the four storage tables,
 * read in a single transaction (one consistent snapshot), with the row
 * counts and a SHA-256 checksum. Files are kept on the "local" disk
 * (storage/app/private/backups/storage), which is not part of the
 * repository.
 *
 * Restoring:
 *  1. verifies the file (format, checksum, counts, duplicate ids, and that
 *     every inventory item, user and location it refers to exists), and
 *     refuses to continue if anything is wrong;
 *  2. takes a checkpoint (a new backup of the current state), so the restore
 *     itself can be undone;
 *  3. replaces the four tables in ONE transaction: if any row fails, nothing
 *     is changed;
 *  4. reads the tables back and compares their checksum with the backup's,
 *     then runs the Module 1 consistency check.
 *
 * Module 1 inventory items, users and the shared activity log are not part of
 * the backup and are never changed by a restore.
 */
class StorageBackup
{
    public const FORMAT = 'ccc-storage-backup';

    // Parents first (insert order); deleted in the reverse order
    public const TABLES = ['storage_locations', 'storage_assignments', 'storage_movements', 'storage_temperature_readings'];

    public const DIRECTORY = 'backups/storage';

    public function __construct(private StorageMonitor $monitor)
    {
    }

    /**
     * Write a backup (checkpoint) of every storage record.
     *
     * @return array{file: string, created_at: string, counts: array<string, int>, checksum: string}
     */
    public function create(string $reason = 'manual'): array
    {
        $createdAt = now();
        $tables = $this->export();

        $backup = [
            'format' => self::FORMAT,
            'version' => 1,
            'created_at' => $createdAt->toIso8601String(),
            'reason' => $reason,
            'database' => DB::connection()->getDatabaseName(),
            'counts' => array_map('count', $tables),
            'checksum' => $this->checksum($tables),
            'tables' => $tables,
        ];

        $file = $createdAt->format('Y-m-d_His_u') . '-' . preg_replace('/[^a-z0-9-]+/', '-', strtolower($reason)) . '.json';
        Storage::disk('local')->put(self::DIRECTORY . '/' . $file, json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return ['file' => $file] + array_intersect_key($backup, array_flip(['created_at', 'counts', 'checksum']));
    }

    /**
     * Check a backup file before it is used.
     *
     * @return array{ok: bool, problems: list<string>, created_at: ?string, counts: array<string, int>}
     */
    public function verify(string $file): array
    {
        $backup = $this->read($file);
        $problems = [];

        if ($backup === null) {
            return ['ok' => false, 'problems' => ['The file is not a readable storage backup.'], 'created_at' => null, 'counts' => []];
        }

        $tables = $backup['tables'];

        if ($this->checksum($tables) !== $backup['checksum']) {
            $problems[] = 'The checksum does not match: the file was changed or damaged after it was written.';
        }

        foreach (self::TABLES as $table) {
            $ids = array_column($tables[$table], 'id');

            if (count($tables[$table]) !== ($backup['counts'][$table] ?? null)) {
                $problems[] = "{$table}: the number of rows does not match the recorded count.";
            }

            if (count($ids) !== count($tables[$table]) || count(array_unique($ids)) !== count($ids)) {
                $problems[] = "{$table}: some rows are missing an id or share the same id (duplicated records).";
            }
        }

        // Every record a storage row points to must exist, or the restore
        // would fail on the database's foreign keys part-way through
        $locations = array_column($tables['storage_locations'], 'id');
        $this->checkReferences($problems, 'storage location', $locations, [
            ...array_column($tables['storage_assignments'], 'storage_location_id'),
            ...array_column($tables['storage_temperature_readings'], 'storage_location_id'),
            ...array_column($tables['storage_movements'], 'from_location_id'),
            ...array_column($tables['storage_movements'], 'to_location_id'),
        ]);
        $this->checkReferences($problems, 'inventory item', DB::table('inventory_items')->pluck('id')->all(), [
            ...array_column($tables['storage_assignments'], 'inventory_item_id'),
            ...array_column($tables['storage_movements'], 'inventory_item_id'),
        ]);
        $this->checkReferences($problems, 'user', DB::table('users')->pluck('id')->all(), [
            ...array_column($tables['storage_movements'], 'user_id'),
            ...array_column($tables['storage_temperature_readings'], 'user_id'),
        ]);

        return ['ok' => $problems === [], 'problems' => $problems, 'created_at' => $backup['created_at'], 'counts' => $backup['counts']];
    }

    /**
     * What restoring the backup would change, per table: records added since
     * the backup (they would be lost), records missing now (they would come
     * back) and records changed since the backup.
     *
     * @return array<string, array{added_since: int, missing_now: int, changed_since: int}>
     */
    public function compare(string $file): array
    {
        $backup = $this->read($file) ?? throw new RuntimeException('The file is not a readable storage backup.');
        $current = $this->export();
        $difference = [];

        foreach (self::TABLES as $table) {
            $saved = collect($backup['tables'][$table])->keyBy('id');
            $now = collect($current[$table])->keyBy('id');

            $difference[$table] = [
                'added_since' => $now->keys()->diff($saved->keys())->count(),
                'missing_now' => $saved->keys()->diff($now->keys())->count(),
                'changed_since' => $now->filter(fn (array $row, $id) => $saved->has($id) && $saved[$id] != $row)->count(),
            ];
        }

        return $difference;
    }

    /**
     * Restore every storage record from a verified backup. Refuses (and
     * changes nothing) if the backup does not pass verify().
     */
    public function restore(string $file): array
    {
        $verification = $this->verify($file);

        if (! $verification['ok']) {
            throw new RuntimeException('The backup was not restored: ' . implode(' ', $verification['problems']));
        }

        $started = microtime(true);
        $backup = $this->read($file);
        $difference = $this->compare($file);

        // Checkpoint of the current state first, so this restore can be undone
        $checkpoint = $this->create('before-restore');

        DB::transaction(function () use ($backup) {
            foreach (array_reverse(self::TABLES) as $table) {
                DB::table($table)->delete();
            }

            foreach (self::TABLES as $table) {
                foreach (array_chunk($backup['tables'][$table], 500) as $rows) {
                    DB::table($table)->insert($rows);
                }
            }
        });

        // Read back what was written: it must be exactly the backup
        $restored = $this->export();
        $finishedAt = now();
        $consistency = $this->monitor->consistency();
        $backupTime = Carbon::parse($backup['created_at']);

        $report = [
            'file' => $file,
            'restored_at' => $finishedAt->toIso8601String(),
            'seconds' => round(microtime(true) - $started, 3),
            'verified' => $this->checksum($restored) === $backup['checksum'],
            'counts' => array_map('count', $restored),
            'difference' => $difference,
            // Anything recorded after the backup was taken is not in it
            'data_loss_window' => [
                'from' => $backup['created_at'],
                'to' => $finishedAt->toIso8601String(),
                'seconds' => (int) $backupTime->diffInSeconds($finishedAt),
            ],
            'checkpoint' => $checkpoint['file'],
            'consistency' => array_map(fn ($issues) => $issues->count(), $consistency),
        ];

        Storage::disk('local')->put(self::DIRECTORY . '/' . $finishedAt->format('Y-m-d_His_u') . '-restore-report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        Log::info('Storage records restored from a backup.', $report);

        return $report;
    }

    // Path of a backup file on the local disk (a bare file name is looked up
    // in the backups folder)
    public function path(string $file): string
    {
        return str_contains($file, '/') ? $file : self::DIRECTORY . '/' . $file;
    }

    // ---------- Shared steps ----------

    // Every row of the four tables, in id order, read in one transaction so
    // they form one consistent snapshot (InnoDB repeatable read)
    private function export(): array
    {
        return DB::transaction(fn () => collect(self::TABLES)
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all());
    }

    private function checksum(array $tables): string
    {
        return hash('sha256', json_encode($tables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function read(string $file): ?array
    {
        $disk = Storage::disk('local');
        $path = $this->path($file);
        $backup = $disk->exists($path) ? json_decode((string) $disk->get($path), true) : null;

        $valid = is_array($backup)
            && ($backup['format'] ?? null) === self::FORMAT
            && is_string($backup['created_at'] ?? null)
            && is_string($backup['checksum'] ?? null)
            && is_array($backup['counts'] ?? null)
            && is_array($backup['tables'] ?? null)
            && collect(self::TABLES)->every(fn (string $table) => is_array($backup['tables'][$table] ?? null));

        return $valid ? $backup : null;
    }

    private function checkReferences(array &$problems, string $label, array $existing, array $referenced): void
    {
        $missing = array_diff(array_unique(array_filter($referenced, fn ($id) => $id !== null)), $existing);

        if ($missing !== []) {
            $problems[] = 'The backup refers to ' . count($missing) . " {$label}(s) that do not exist (id " . implode(', ', array_slice($missing, 0, 10)) . ').';
        }
    }
}

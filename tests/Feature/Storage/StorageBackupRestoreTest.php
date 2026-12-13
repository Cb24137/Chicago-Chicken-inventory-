<?php

namespace Tests\Feature\Storage;

use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Models\User;
use App\Services\Storage\StorageBackup;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDOException;
use RuntimeException;
use Tests\Concerns\WorksWithStorage;
use Tests\TestCase;

/**
 * Module 3 reliability, scenario 4.4.2 (backup and restore); tactics 10
 * (checkpoint / rollback) and 12 (backup and restore).
 *
 * Backups go to a fake disk and only the test database is restored. Each
 * restore is checked against the data itself: after "losing" and
 * "corrupting" records, every row of the four storage tables must equal the
 * backup again, the restore must report what it replaced and the data-loss
 * window, and the checkpoint it takes first must be able to undo it.
 */
class StorageBackupRestoreTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithStorage;

    private User $staff;
    private StorageBackup $backups;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->staff = User::factory()->create(['role' => 'staff']);
        $this->backups = app(StorageBackup::class);
    }

    // A small but complete set of storage records, made through the application
    private function storageRecords(): array
    {
        $chicken = $this->item(['item_name' => 'Chicken Wings']);
        $buns = $this->item(['item_name' => 'Burger Buns', 'category' => 'Food', 'unit' => 'pcs', 'quantity' => 40]);
        $freezer = $this->location('Walk-in Freezer', ['min_temperature' => -25, 'max_temperature' => -18, 'capacity' => 100, 'capacity_unit' => 'kg']);
        $shelf = $this->location('Dry Store', ['type' => 'Dry Storage']);

        $this->assign($chicken, $freezer, '20')->assertSessionHas('success');
        $this->assign($buns, $shelf, '30')->assertSessionHas('success');
        $this->transfer($chicken, $freezer, $shelf, '5')->assertSessionHas('success');
        $this->actingAs($this->staff)->post(route('storage.temperatures.store', $freezer), ['temperature' => '-20', 'recorded_at' => now()->format('Y-m-d\TH:i')])->assertSessionHas('success');

        return [$chicken, $buns, $freezer, $shelf];
    }

    private function storageTables(): array
    {
        return collect(StorageBackup::TABLES)
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }

    private function backupFile(string $file): array
    {
        return json_decode(Storage::disk('local')->get($this->backups->path($file)), true);
    }

    // Change a backup file's contents (optionally keeping its checksum valid)
    private function tamper(string $file, callable $change, bool $fixChecksum = false): void
    {
        $backup = $this->backupFile($file);
        $backup = $change($backup);

        if ($fixChecksum) {
            $backup['checksum'] = hash('sha256', json_encode($backup['tables'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        Storage::disk('local')->put($this->backups->path($file), json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    // ---------- Backup ----------

    public function test_a_backup_holds_every_storage_record_with_counts_and_a_checksum(): void
    {
        $this->storageRecords();

        $this->artisan('storage:backup', ['--reason' => 'Before Stocktake'])
            ->expectsOutputToContain('Backup written: storage/app/private/backups/storage/')
            ->expectsOutputToContain('storage_assignments: 3 rows')
            ->assertExitCode(0);

        $files = Storage::disk('local')->files(StorageBackup::DIRECTORY);
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('-before-stocktake.json', $files[0]);

        $backup = json_decode(Storage::disk('local')->get($files[0]), true);
        $this->assertSame(StorageBackup::FORMAT, $backup['format']);
        $this->assertSame(['storage_locations' => 2, 'storage_assignments' => 3, 'storage_movements' => 3, 'storage_temperature_readings' => 1], $backup['counts']);
        $this->assertEquals($this->storageTables(), $backup['tables']);
        $this->assertSame(hash('sha256', json_encode($backup['tables'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $backup['checksum']);
        $this->assertSame(['ok' => true, 'problems' => []], array_intersect_key($this->backups->verify(basename($files[0])), ['ok' => 1, 'problems' => 1]));

        // Kept outside the web root (storage/app/private), never under public/
        $this->assertSame(storage_path('app/private'), config('filesystems.disks.local.root'));
    }

    // ---------- Restore after loss and corruption ----------

    public function test_lost_and_corrupted_records_are_restored_exactly_and_the_restore_is_reported(): void
    {
        [$chicken, $buns, $freezer, $shelf] = $this->storageRecords();
        $this->freezeSecond();
        $file = $this->backups->create('daily')['file'];
        $original = $this->storageTables();
        $stock = DB::table('inventory_items')->orderBy('id')->get(['id', 'quantity'])->all();

        // 90 seconds later: an assignment is lost, a quantity and a location are
        // corrupted, a temperature record is lost, and a new location is added
        $this->travel(90)->seconds();
        DB::table('storage_assignments')->where('inventory_item_id', $buns->id)->delete();
        DB::table('storage_assignments')->where('inventory_item_id', $chicken->id)->where('storage_location_id', $freezer->id)->update(['quantity' => 999]);
        DB::table('storage_locations')->where('id', $shelf->id)->update(['name' => 'CORRUPTED', 'is_active' => 0]);
        DB::table('storage_temperature_readings')->delete();
        $this->location('Added After Backup');
        $logsBefore = DB::table('activity_logs')->count();

        $this->artisan('storage:verify-backup', ['file' => $file])
            ->expectsOutputToContain('is intact')
            ->assertExitCode(0);
        $this->assertSame(
            ['added_since' => 1, 'missing_now' => 0, 'changed_since' => 1],
            $this->backups->compare($file)['storage_locations']
        );

        $report = $this->backups->restore($file);

        // Every row is exactly as in the backup
        $this->assertSame($original, $this->storageTables());
        $this->assertTrue($report['verified']);
        $this->assertSame(['storage_locations' => 2, 'storage_assignments' => 3, 'storage_movements' => 3, 'storage_temperature_readings' => 1], $report['counts']);
        $this->assertSame(['added_since' => 0, 'missing_now' => 1, 'changed_since' => 1], $report['difference']['storage_assignments']);
        $this->assertSame(['added_since' => 0, 'missing_now' => 1, 'changed_since' => 0], $report['difference']['storage_temperature_readings']);

        // Data-loss window: from the backup to the end of the restore
        $this->assertSame(90, $report['data_loss_window']['seconds']);
        $this->assertSame(now()->subSeconds(90)->toIso8601String(), $report['data_loss_window']['from']);
        $this->assertSame(['over_assigned' => 0, 'invalid_assignments' => 0], $report['consistency']);
        $this->assertIsFloat($report['seconds']);

        // Module 1 stock and the activity history are not part of a restore
        $this->assertEquals($stock, DB::table('inventory_items')->orderBy('id')->get(['id', 'quantity'])->all());
        $this->assertSame($logsBefore, DB::table('activity_logs')->count());

        // The pages show the restored records again
        $this->actingAs($this->staff)->get(route('storage-locations.show', $freezer))->assertOk()->assertSee('15 kg');
        $this->get(route('storage-locations.index'))->assertSee('Dry Store')->assertDontSee('CORRUPTED')->assertDontSee('Added After Backup');

        // A report file is written next to the backups
        $this->assertNotEmpty(array_filter(Storage::disk('local')->files(StorageBackup::DIRECTORY), fn ($f) => str_ends_with($f, '-restore-report.json')));
    }

    public function test_the_restore_command_asks_first_and_reports_time_window_and_checkpoint(): void
    {
        $this->storageRecords();
        $file = $this->backups->create('daily')['file'];
        DB::table('storage_assignments')->delete();

        $this->artisan('storage:restore', ['file' => $file])
            ->expectsOutputToContain('chicago_chicken_inventory_test')
            ->expectsConfirmation('Restore now?', 'no')
            ->expectsOutput('Nothing was restored.')
            ->assertExitCode(1);
        $this->assertSame(0, DB::table('storage_assignments')->count());

        $this->artisan('storage:restore', ['file' => $file, '--force' => true])
            ->expectsOutputToContain('Records match the backup: yes')
            ->expectsOutputToContain('Data-loss window')
            ->expectsOutputToContain('Checkpoint of the state before the restore')
            ->expectsOutputToContain('0 over-assigned item(s), 0 invalid assignment(s)')
            ->assertExitCode(0);
        $this->assertSame(3, DB::table('storage_assignments')->count());
    }

    // ---------- Tactic 10: checkpoint / rollback ----------

    public function test_the_checkpoint_taken_before_a_restore_can_undo_it(): void
    {
        $this->storageRecords();
        $file = $this->backups->create('daily')['file'];

        // Work done after the backup
        $later = $this->location('Added After Backup');
        $this->assign($this->item(['item_name' => 'Fries']), $later, '3')->assertSessionHas('success');
        $current = $this->storageTables();

        $report = $this->backups->restore($file);
        $this->assertModelMissing($later);

        // The checkpoint holds exactly the state from just before the restore
        $this->assertEquals($current, $this->backupFile($report['checkpoint'])['tables']);

        // Rolling back to it brings the later work back
        $this->backups->restore($report['checkpoint']);
        $this->assertSame($current, $this->storageTables());
        $this->assertModelExists($later);
    }

    public function test_a_restore_that_fails_part_way_changes_nothing(): void
    {
        $this->storageRecords();
        $file = $this->backups->create('daily')['file'];
        $this->location('Added After Backup');
        DB::table('storage_assignments')->limit(1)->delete();
        $before = $this->storageTables();

        // The disk fills up while the movements are being written back:
        // locations and assignments are already replaced at that point
        $failed = false;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$failed) {
            if (! $failed && str_starts_with($sql, 'insert into `storage_movements`')) {
                $failed = true;

                throw new QueryException('mysql', $sql, $bindings, new PDOException('SQLSTATE[HY000]: General error: 1030 Got error 28 "No space left on device" from storage engine InnoDB'));
            }
        });

        try {
            $this->backups->restore($file);
            $this->fail('The restore should have failed.');
        } catch (QueryException) {
        }

        $this->assertTrue($failed);
        $this->assertSame($before, $this->storageTables(), 'A failed restore must leave the records as they were.');
    }

    // ---------- Refusing damaged or unusable backups ----------

    public function test_a_changed_or_damaged_backup_is_refused_and_nothing_is_restored(): void
    {
        $this->storageRecords();
        $file = $this->backups->create('daily')['file'];
        DB::table('storage_assignments')->limit(1)->delete();
        $before = $this->storageTables();

        // Changed after it was written (checksum no longer matches)
        $this->tamper($file, function (array $backup) {
            $backup['tables']['storage_assignments'][0]['quantity'] = '9999.00';

            return $backup;
        });

        $result = $this->backups->verify($file);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('checksum does not match', implode(' ', $result['problems']));

        $this->artisan('storage:restore', ['file' => $file, '--force' => true])
            ->expectsOutputToContain('checksum does not match')
            ->expectsOutput('Nothing was restored.')
            ->assertExitCode(1);

        try {
            $this->backups->restore($file);
            $this->fail('A damaged backup must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('The backup was not restored', $e->getMessage());
        }

        $this->assertSame($before, $this->storageTables());
        $this->assertSame([], array_filter(Storage::disk('local')->files(StorageBackup::DIRECTORY), fn ($f) => str_contains($f, 'before-restore')), 'No checkpoint is needed when nothing is restored.');
    }

    public function test_backups_with_duplicate_rows_wrong_counts_or_missing_references_are_refused(): void
    {
        [$chicken] = $this->storageRecords();
        $file = $this->backups->create('daily')['file'];

        $problems = function (callable $change) use ($file): string {
            $copy = 'copy-' . uniqid() . '.json';
            Storage::disk('local')->put($this->backups->path($copy), Storage::disk('local')->get($this->backups->path($file)));
            $this->tamper($copy, $change, fixChecksum: true);
            $result = $this->backups->verify($copy);
            $this->assertFalse($result['ok']);

            return implode(' ', $result['problems']);
        };

        $this->assertStringContainsString('share the same id', $problems(function ($b) {
            $b['tables']['storage_assignments'][] = $b['tables']['storage_assignments'][0];
            $b['counts']['storage_assignments']++;

            return $b;
        }));
        $this->assertStringContainsString('does not match the recorded count', $problems(function ($b) {
            $b['counts']['storage_movements'] = 99;

            return $b;
        }));
        $this->assertStringContainsString('storage location(s) that do not exist', $problems(function ($b) {
            array_shift($b['tables']['storage_locations']);
            $b['counts']['storage_locations']--;

            return $b;
        }));

        // An inventory item deleted from Module 1 since the backup
        DB::table('storage_movements')->delete();
        DB::table('storage_assignments')->where('inventory_item_id', $chicken->id)->delete();
        DB::table('inventory_items')->where('id', $chicken->id)->delete();
        $this->assertStringContainsString('inventory item(s) that do not exist', implode(' ', $this->backups->verify($file)['problems']));

        // Not a backup at all
        Storage::disk('local')->put($this->backups->path('random.json'), '{"hello": "world"}');
        $this->assertSame(['The file is not a readable storage backup.'], $this->backups->verify('random.json')['problems']);
        $this->assertFalse($this->backups->verify('does-not-exist.json')['ok']);
    }

    // ---------- Tactic 11: state resynchronisation with Module 1 ----------

    public function test_storage_records_out_of_step_with_module_1_are_detected_and_corrected(): void
    {
        $chicken = $this->item(['item_name' => 'Chicken Wings', 'quantity' => 30]);
        $buns = $this->item(['item_name' => 'Burger Buns', 'unit' => 'pcs', 'quantity' => 40]);
        $freezer = $this->location('Walk-in Freezer');
        $shelf = $this->location('Dry Store', ['type' => 'Dry Storage']);
        $this->assign($chicken, $freezer, '20')->assertSessionHas('success');
        $this->assign($buns, $shelf, '10')->assertSessionHas('success');

        $this->artisan('storage:check-consistency')->expectsOutput('Storage records are consistent with Module 1 stock.')->assertExitCode(0);

        // Outside the application (a direct database edit, an old import):
        // stock lowered below what is assigned, and part of a bun recorded
        DB::table('inventory_items')->where('id', $chicken->id)->update(['quantity' => 12]);
        DB::table('storage_assignments')->where('inventory_item_id', $buns->id)->update(['quantity' => 2.5]);

        $this->artisan('storage:check-consistency')
            ->expectsOutput('Over-assigned: Chicken Wings has 20 kg assigned but only 12 kg in stock.')
            ->expectsOutput('Invalid quantity: Burger Buns in Dry Store is recorded as 2.5 pcs.')
            ->assertExitCode(1);

        $this->actingAs($this->staff)->get(route('storage.monitoring.index'))->assertOk()
            ->assertSee('Over-assigned')
            ->assertSee('Invalid quantity')
            ->assertSee(route('storage.assignments.edit', StorageAssignment::where('inventory_item_id', $buns->id)->sole()), false);

        // Corrected through the normal Correct Assignment form after a count
        $this->correct(StorageAssignment::where('inventory_item_id', $chicken->id)->sole(), '12')->assertSessionHas('success');
        $this->correct(StorageAssignment::where('inventory_item_id', $buns->id)->sole(), '2')->assertSessionHas('success');

        $this->artisan('storage:check-consistency')->expectsOutput('Storage records are consistent with Module 1 stock.')->assertExitCode(0);
        $this->actingAs($this->staff)->get(route('storage.monitoring.index'))->assertDontSee('Over-assigned')->assertDontSee('Invalid quantity');

        // Each correction is in the history with who made it
        $this->assertSame(2, DB::table('storage_movements')->where('type', 'corrected')->where('user_id', $this->staff->id)->count());
    }

    public function test_a_restore_reports_records_that_no_longer_match_module_1_stock(): void
    {
        [$chicken] = $this->storageRecords();
        $file = $this->backups->create('daily')['file'];

        // After the backup, stock is used up and storage emptied to match
        DB::table('storage_assignments')->where('inventory_item_id', $chicken->id)->delete();
        DB::table('inventory_items')->where('id', $chicken->id)->update(['quantity' => 4]);

        // The backup still says 20 kg is stored: the restore succeeds but says so
        $report = $this->backups->restore($file);
        $this->assertSame(1, $report['consistency']['over_assigned']);
        $this->artisan('storage:check-consistency')->expectsOutputToContain('Over-assigned: Chicken Wings')->assertExitCode(1);
    }
}

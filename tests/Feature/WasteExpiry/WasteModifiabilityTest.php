<?php

namespace Tests\Feature\WasteExpiry;

use App\Enums\WasteReason;
use App\Models\WasteExpiryRecord;
use App\Reports\WasteReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\WorksWithWasteRecords;
use Tests\TestCase;

// Module 4 modifiability scenario QAS-MOD-01 (tactics M1 to M3): TC-22.
// These tests guard the design that keeps "add a waste reason" a change to
// one or two files: nothing in the module repeats the list of reasons.
class WasteModifiabilityTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithWasteRecords;

    private const MODULE_FILES = [
        'app/Http/Controllers/WasteExpiry',
        'app/Http/Requests/WasteExpiry',
        'app/Services/WasteExpiry',
        'app/Policies/WasteExpiryRecordPolicy.php',
        'app/Models/WasteExpiryRecord.php',
        'resources/views/waste-expiry',
        'resources/views/components/waste-reason-select.blade.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createWasteUsers();
    }

    // M2: every reason in the enum works everywhere without further code
    public function test_tc22_every_reason_in_the_enum_is_validated_offered_filtered_and_counted(): void
    {
        $this->actingAs($this->staff);

        $create = $this->get(route('waste-expiry.create'))->assertOk();
        $index = $this->get(route('waste-expiry.index'))->assertOk();

        foreach (WasteReason::cases() as $reason) {
            // Validation accepts it
            $this->post(route('waste-expiry.store'), $this->wasteForm(['reason' => $reason->value]))->assertSessionHasNoErrors();

            // The create form and the list filter offer it
            $option = '<option value="' . $reason->value . '" >' . $reason->label() . '</option>';
            $create->assertSee($option, false);
            $index->assertSee($option, false);

            // The filter accepts it and the badge shows its label
            $this->get(route('waste-expiry.index', ['reason' => $reason->value]))
                ->assertOk()
                ->assertViewHas('records', fn ($records) => $records->count() === 1)
                ->assertSee('<span class="ccc-badge ' . $reason->tone() . '">' . $reason->label() . '</span>', false);
        }

        // Every reason with a summary card is counted on the list page
        $response = $this->get(route('waste-expiry.index'));

        foreach (WasteReason::summarised() as $reason) {
            $this->assertSame(1, $response->viewData('summary')[$reason->value]);
            $response->assertSee($reason->summaryLabel());
        }

        $this->assertCount(2 + count(WasteReason::summarised()), $response->viewData('summaryCards'));
        $this->assertSame(count(WasteReason::cases()), WasteExpiryRecord::count());
    }

    // M2: the module's source files never spell out the list of reasons
    public function test_tc22_no_module_file_hard_codes_the_reason_list(): void
    {
        $offenders = [];

        foreach ($this->moduleFiles() as $file) {
            $source = File::get($file);

            foreach (['spoiled', 'damaged'] as $value) {
                if (preg_match('/[\'"]' . $value . '[\'"]/', $source)) {
                    $offenders[] = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file) . " contains '{$value}'";
                }
            }
        }

        $this->assertSame([], $offenders, 'Reasons must come from App\Enums\WasteReason');

        // The waste report (Reports module) keeps a copy of the labels; this
        // fails as soon as the two drift apart
        $this->assertSame(WasteReason::options(), WasteReport::REASONS);
    }

    // M1: each class has one job, and the controller holds no rules
    public function test_responsibilities_are_split_between_cohesive_classes(): void
    {
        $controller = File::get(app_path('Http/Controllers/WasteExpiry/WasteExpiryRecordController.php'));

        // No validation rules for saving, no transactions, no counting and no direct writes in the controller
        foreach (["'required'", 'DB::', '->count()', 'WasteExpiryRecord::create(', 'Record->update(', 'Record->delete()', 'Record->restore()', '->save()'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $controller, "The controller contains {$forbidden}");
        }

        foreach ([
            \App\Http\Requests\WasteExpiry\WasteExpiryRecordRequest::class => 'rules',
            \App\Http\Requests\WasteExpiry\WasteRecordFilterRequest::class => 'rules',
            \App\Policies\WasteExpiryRecordPolicy::class => 'update',
            \App\Services\WasteExpiry\WasteRecordService::class => 'create',
            \App\Services\WasteExpiry\WasteSummaryService::class => 'counts',
        ] as $class => $method) {
            $this->assertTrue(method_exists($class, $method), "{$class}::{$method}()");
        }

        // The same rules validate creating and updating (one Form Request)
        $this->assertSame(1, substr_count($controller, 'WasteExpiryRecordRequest $request, WasteExpiryRecord'));
    }

    // M3: operational values are configuration, changed without touching code
    public function test_operational_values_are_bound_at_configuration_time(): void
    {
        $own = $this->wasteRecordOf($this->staff);
        WasteExpiryRecord::factory()->count(14)->create();

        // Edit window: 24 hours by default, 1 hour after a configuration change
        $this->travel(2)->hours();
        $this->assertTrue($this->staff->can('update', $own->fresh()));
        config(['waste.edit_window_hours' => 1]);
        $this->assertFalse($this->staff->can('update', $own->fresh()));

        // Page size
        config(['waste.per_page' => 5, 'waste.max_per_page' => 8]);
        $this->actingAs($this->staff);
        $this->assertCount(5, $this->get(route('waste-expiry.index'))->viewData('records'));
        $this->assertCount(8, $this->get(route('waste-expiry.index', ['per_page' => 30]))->viewData('records'));

        // Units: a new unit is accepted and offered as soon as it is configured
        $this->post(route('waste-expiry.store'), $this->wasteForm(['unit' => 'tray']))->assertSessionHasErrors('unit');
        config(['waste.units' => [...config('waste.units'), 'tray']]);
        $this->post(route('waste-expiry.store'), $this->wasteForm(['unit' => 'tray']))->assertSessionHasNoErrors();
        $this->get(route('waste-expiry.create'))->assertSee('<option value="tray" selected>Tray</option>', false);

        // Undo window
        config(['waste.undo_window_minutes' => 3, 'waste.edit_window_hours' => 24]);
        $record = $this->wasteRecordOf($this->staff);
        $this->delete(route('waste-expiry.destroy', $record));
        $this->travel(4)->minutes();
        $this->patch(route('waste-expiry.restore', $record->id))->assertForbidden();

        // None of these values is written into the module's source
        foreach ($this->moduleFiles() as $file) {
            $this->assertDoesNotMatchRegularExpression('/subHours\(\s*\d+|subMinutes\(\s*\d+|subDays\(\s*\d+|paginate\(\s*\d+|take\(\s*\d+/', File::get($file), $file);
        }
    }

    private function moduleFiles(): array
    {
        $files = [];

        foreach (self::MODULE_FILES as $path) {
            $path = base_path($path);
            $files = array_merge($files, is_dir($path)
                ? array_map(fn ($file) => $file->getPathname(), File::allFiles($path))
                : [$path]);
        }

        return $files;
    }
}

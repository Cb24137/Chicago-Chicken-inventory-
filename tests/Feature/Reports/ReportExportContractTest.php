<?php

namespace Tests\Feature\Reports;

use App\Models\InventoryItem;
use App\Models\User;
use App\Models\WasteExpiryRecord;
use App\Support\Quiet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

// Reports & Analytics: the exact download contract of the CSV and PDF exports
// (status, headers, filename and content), recorded before the export code
// moves out of the controller. Output must stay exactly the same.
class ReportExportContractTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-15 14:05:00'));
        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin One']);

        Quiet::run(function () {
            InventoryItem::create(['item_name' => 'Chicken Wings', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 2, 'minimum_stock' => 5, 'unit_price' => 12.5]);
            InventoryItem::create(['item_name' => 'Milk', 'category' => 'Beverage', 'unit' => 'litre', 'quantity' => 30, 'minimum_stock' => 10, 'unit_price' => 6.8]);
            InventoryItem::create(['item_name' => 'Cooking Oil', 'category' => 'Food', 'unit' => 'litre', 'quantity' => 0, 'minimum_stock' => 4, 'unit_price' => 9.99]);

            foreach ([
                ['Chicken Wings', 1.5, 'kg', 'expired', '2026-06-01', '2026-06-03'],
                ['Milk', 2, 'litre', 'spoiled', null, '2026-05-20'],
                ['=SUM(A1)', 3, 'pcs', 'damaged', '2026-02-01', '2026-02-02'],
                ['Cooking Oil', 500, 'ml', 'expired', '2026-01-10', '2026-01-12'],
            ] as [$item, $quantity, $unit, $reason, $expiry, $date]) {
                WasteExpiryRecord::create([
                    'item_name' => $item, 'quantity' => $quantity, 'unit' => $unit, 'reason' => $reason,
                    'expiry_date' => $expiry, 'record_date' => $date,
                ]);
            }
        });
    }

    public function test_csv_export_keeps_its_headers_and_exact_content(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('reports.export', ['report' => 'waste', 'format' => 'csv', 'from' => '2026-01-01', 'to' => '2026-06-15']))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename=chicago-chicken-city-waste-report-2026-06-15.csv');

        // Byte order mark, quoting, number and money formats, empty cells,
        // date cells and formula escaping, row by row
        $this->assertSame("\xEF\xBB\xBF" . implode("\n", [
            '"Chicago Chicken City"',
            '"Waste & Expiry Report"',
            'Period,"01 Jan 2026 to 15 Jun 2026"',
            'Generated,"15 Jun 2026, 2:05 PM by Admin One"',
            '',
            'Summary',
            '"Waste records",4',
            '"Expired products",2',
            '"Damaged or spoiled",2',
            '"Estimated cost","RM 37.35"',
            '',
            '"Waste quantities by unit"',
            'Unit,Records,"Total quantity"',
            'kg,1,1.5',
            'litre,1,2',
            'pcs,1,3',
            'ml,1,500',
            '',
            '"Waste records"',
            '"Record date",Item,Quantity,Unit,Reason,"Expiry date","Estimated cost (RM)"',
            '2026-06-03,"Chicken Wings",1.5,kg,Expired,2026-06-01,18.75',
            '2026-05-20,Milk,2,litre,Spoiled,,13.60',
            "2026-02-02,'=SUM(A1),3,pcs,Damaged,2026-02-01,",
            '2026-01-12,"Cooking Oil",500,ml,Expired,2026-01-10,5.00',
        ]) . "\n", $response->streamedContent());
    }

    public function test_csv_export_lists_the_filters_and_escapes_the_users_name(): void
    {
        $staff = User::factory()->create(['role' => 'staff', 'name' => '=Staff Two']);

        $csv = $this->actingAs($staff)
            ->get(route('reports.export', ['report' => 'waste', 'format' => 'csv', 'reason' => 'expired']))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString("Generated,\"15 Jun 2026, 2:05 PM by '=Staff Two\"\nFilters,\"Reason: Expired\"\n\nSummary\n\"Waste records\",2\n", $csv);
    }

    public function test_pdf_export_keeps_its_headers_and_document_settings(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('reports.export', ['report' => 'waste', 'format' => 'pdf']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename=chicago-chicken-city-waste-report-2026-06-15.pdf');

        $pdf = $response->getContent();
        $this->assertSame((string) strlen($pdf), $response->headers->get('Content-Length'));
        $this->assertStringStartsWith('%PDF-1.7', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        // A4 landscape, with subset DejaVu fonts embedded
        $this->assertStringContainsString('/MediaBox [0.000 0.000 841.890 595.280]', $pdf);
        $this->assertMatchesRegularExpression('/\/BaseFont \/[A-Z]{6}\+DejaVuSans\b/', $pdf);
    }

    public function test_export_errors_keep_their_status_codes(): void
    {
        $this->actingAs($this->admin);
        $this->get('/reports/waste/export/xlsx')->assertNotFound();
        $this->get('/reports/unknown/export/csv')->assertNotFound();

        $this->from(route('reports.show', 'waste'))
            ->get(route('reports.export', ['report' => 'waste', 'format' => 'csv', 'reason' => 'stolen']))
            ->assertRedirect(route('reports.show', 'waste'))
            ->assertSessionHasErrors(['reason' => 'The selected reason is invalid.']);

        $this->from(route('reports.show', 'waste'))
            ->get(route('reports.export', ['report' => 'waste', 'format' => 'pdf', 'from' => '2026-05-01', 'to' => '2026-04-01']))
            ->assertRedirect(route('reports.show', 'waste'))
            ->assertSessionHasErrors(['to' => 'The end date field must be a date after or equal to start date.']);

        $staff = User::factory()->create(['role' => 'staff']);
        $this->actingAs($staff)->get(route('reports.export', ['report' => 'purchases', 'format' => 'pdf']))->assertForbidden();
    }
}

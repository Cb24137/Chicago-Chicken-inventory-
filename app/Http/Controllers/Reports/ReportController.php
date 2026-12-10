<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Reports\InventoryReport;
use App\Reports\OperationalSummaryReport;
use App\Reports\PurchaseReport;
use App\Reports\ReportExporter;
use App\Reports\ReportFilters;
use App\Reports\StorageReport;
use App\Reports\SupplierReport;
use App\Reports\WasteReport;
use App\Support\ReportingPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

// Reports & Analytics: on-screen reports with CSV, PDF and print output.
// Every figure is calculated from MySQL when the report is requested.
// The export files themselves are produced by ReportExporter.
class ReportController extends Controller
{
    // Report key => tab label
    public const REPORTS = [
        'inventory' => 'Inventory',
        'purchases' => 'Purchases',
        'suppliers' => 'Suppliers',
        'storage' => 'Storage',
        'waste' => 'Waste & Expiry',
        'summary' => 'Operational Summary',
    ];

    // Reports staff may open; admins can open all of them
    public const STAFF_REPORTS = ['inventory', 'storage', 'waste'];

    private const BUILDERS = [
        'inventory' => InventoryReport::class,
        'purchases' => PurchaseReport::class,
        'suppliers' => SupplierReport::class,
        'storage' => StorageReport::class,
        'waste' => WasteReport::class,
        'summary' => OperationalSummaryReport::class,
    ];

    // Filters each report accepts (besides the from/to dates)
    private const FILTERS = [
        'inventory' => ['category', 'stock_status'],
        'purchases' => ['supplier_id', 'status'],
        'suppliers' => [],
        'storage' => ['type', 'location_status'],
        'waste' => ['reason'],
        'summary' => [],
    ];

    public function __construct(private ReportExporter $exporter)
    {
    }

    public function index(Request $request)
    {
        return redirect()->route('reports.show', array_key_first($this->allowedReports($request)));
    }

    public function show(Request $request, string $report)
    {
        $this->authorizeReport($report);
        $filters = $this->filters($request, $report);

        return view('reports.show', [
            'reportKey' => $report,
            'reports' => $this->allowedReports($request),
            'report' => $this->build($report, $filters),
            'filters' => $filters,
            'filterSummary' => $this->filterSummary($filters),
            'presets' => $this->presets(),
            'suppliers' => $report === 'purchases' ? Supplier::orderBy('name')->get(['id', 'name']) : collect(),
            'generatedAt' => now(),
        ]);
    }

    public function export(Request $request, string $report, string $format)
    {
        $this->authorizeReport($report);
        abort_unless(in_array($format, ['csv', 'pdf'], true), 404);

        $filters = $this->filters($request, $report);
        $data = $this->build($report, $filters);
        $meta = [
            'generatedAt' => now(),
            'generatedBy' => $request->user()->name,
            'filterSummary' => $this->filterSummary($filters),
        ];
        $filename = "chicago-chicken-city-{$report}-report-" . now()->format('Y-m-d') . ".{$format}";

        if ($format === 'pdf') {
            return $this->exporter->pdf($data, $meta)->download($filename);
        }

        return response()->streamDownload(
            fn () => $this->exporter->writeCsv($data, $meta),
            $filename,
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    private function authorizeReport(string $report): void
    {
        abort_unless(array_key_exists($report, self::REPORTS), 404);

        Gate::authorize('view-report', $report);
    }

    private function allowedReports(Request $request): array
    {
        return array_filter(
            self::REPORTS,
            fn ($key) => $request->user()->can('view-report', $key),
            ARRAY_FILTER_USE_KEY
        );
    }

    private function build(string $report, ReportFilters $filters): array
    {
        return app(self::BUILDERS[$report])->build($filters);
    }

    // Validated filters; the period defaults to this year
    private function filters(Request $request, string $report): ReportFilters
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'category' => ['nullable', Rule::in(InventoryItem::CATEGORIES)],
            'stock_status' => ['nullable', Rule::in(array_keys(InventoryItem::STOCK_STATUSES))],
            'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')],
            'status' => ['nullable', Rule::in(array_keys(Purchase::STATUSES))],
            'type' => ['nullable', Rule::in(StorageReport::TYPES)],
            'location_status' => ['nullable', Rule::in(['active', 'inactive'])],
            'reason' => ['nullable', Rule::in(array_keys(WasteReport::REASONS))],
        ], [], [
            'from' => 'start date',
            'to' => 'end date',
        ]);

        return new ReportFilters(
            isset($data['from']) ? Carbon::parse($data['from'])->startOfDay() : now()->startOfYear(),
            isset($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay(),
            Arr::only($data, self::FILTERS[$report]),
        );
    }

    // The filters in use, in words, for the report header and exports
    private function filterSummary(ReportFilters $filters): array
    {
        $supplierId = $filters->get('supplier_id');

        return array_filter([
            'Category' => $filters->get('category'),
            'Stock status' => InventoryItem::STOCK_STATUSES[(string) $filters->get('stock_status')] ?? null,
            'Supplier' => $supplierId ? Supplier::find($supplierId)?->name : null,
            'Status' => Purchase::STATUSES[(string) $filters->get('status')] ?? null,
            'Type' => $filters->get('type'),
            'Location status' => ['active' => 'Active', 'inactive' => 'Inactive'][(string) $filters->get('location_status')] ?? null,
            'Reason' => WasteReport::REASONS[(string) $filters->get('reason')] ?? null,
        ]);
    }

    // Quick date ranges shown above the filters (the same as on the dashboard)
    private function presets(): array
    {
        return collect(ReportingPeriod::PRESETS)
            ->mapWithKeys(function ($label, $key) {
                $period = ReportingPeriod::preset($key);

                return [$label => [$period->from, $period->to]];
            })
            ->all();
    }
}

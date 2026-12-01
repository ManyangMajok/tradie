<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReportRequest;
use App\Services\AdminReports;
use App\Support\CrudResources;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(ReportRequest $request, AdminReports $reports): Response
    {
        $filters = $request->validated();
        $records = $reports->query($filters['report'], $filters['from'], $filters['to'])
            ->orderByDesc('id')->paginate(25)->appends($filters)
            ->through(fn ($record) => $reports->row($filters['report'], $record));

        return Inertia::render('Crud/Reports', [
            'navigation' => CrudResources::navigation(),
            'filters' => $filters,
            'definitions' => AdminReports::DEFINITIONS,
            'summary' => $reports->summary($filters['from'], $filters['to']),
            'records' => $records,
            'timezone' => config('app.timezone'),
        ]);
    }

    public function export(ReportRequest $request, AdminReports $reports): StreamedResponse
    {
        $filters = $request->validated();
        $report = $filters['report'];
        $query = $reports->query($report, $filters['from'], $filters['to']);

        return response()->streamDownload(function () use ($query, $report, $reports) {
            $stream = fopen('php://output', 'w');
            fwrite($stream, "\xEF\xBB\xBF"); // UTF-8 marker for Excel names and locations.
            $columns = AdminReports::DEFINITIONS[$report]['columns'];
            if (in_array($report, ['jobs', 'fundis', 'clients', 'value'], true)) {
                $columns[array_key_last($columns)] .= ' ('.config('app.timezone').')';
            }
            fputcsv($stream, $columns, escape: '');
            // Bounded chunks retain eager loading and export all rows, not just a page.
            // Grouped outcome IDs are aggregate aliases and cannot be used in a WHERE clause.
            $records = $report === 'outcomes' ? $query->orderByDesc('id')->lazy(500) : $query->lazyByIdDesc(500);
            foreach ($records as $record) {
                fputcsv($stream, array_map($reports->csvCell(...), $reports->row($report, $record)['cells']), escape: '');
            }
            fclose($stream);
        }, "tradie-{$report}-{$filters['from']}-{$filters['to']}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

<?php

namespace App\Services;

use App\Models\Job;
use App\Models\JobCompletionReport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AdminReports
{
    public function __construct(private readonly AdminReportMetrics $metrics) {}

    public const DEFINITIONS = [
        'outcomes' => ['label' => 'Job outcomes', 'basis' => 'Jobs created in this period, grouped by area and trade using their current status. Completed includes confirmed jobs. Open unassigned includes offers awaiting acceptance; cancelled and disputed jobs are counted separately. These are current outcomes, not events that occurred during the period.', 'columns' => ['Area', 'Trade', 'Total jobs', 'Completed / confirmed', 'Cancelled', 'Disputed', 'Open unassigned', 'Open assigned']],
        'performance' => ['label' => 'Fundi performance', 'basis' => 'Fundi accounts added on or before the end date, including those with no activity. Offers are filtered by date offered; pending and superseded offers are excluded. Acceptance is accepted / offered, using current offer status. Average response measures time to accept, for accepted offers only. Completions and value use report submission dates, including disputed work. Ratings are current all-time ratings. N/A means no qualifying data.', 'columns' => ['Fundi', 'Business', 'Offers received', 'Accepted', 'Declined', 'Expired', 'Acceptance (%)', 'Avg time to accept (min)', 'Completions reported', 'Reported value (KES)', 'Current rating / 5', 'All-time reviews']],
        'jobs' => ['label' => 'Jobs', 'basis' => 'Jobs created in this period. Status and assignment reflect their current state.', 'columns' => ['Job reference', 'Client', 'Assigned fundi', 'Trade', 'Status', 'Created at']],
        'fundis' => ['label' => 'Fundis', 'basis' => 'Fundi accounts created in this period, including independent fundis. Business details and ratings are current.', 'columns' => ['Fundi', 'Email', 'Business', 'Account status', 'Rating / 5', 'Reviews', 'Created at']],
        'clients' => ['label' => 'Clients', 'basis' => 'Client accounts created in this period. Account status and property counts are current.', 'columns' => ['Client', 'Email', 'Phone', 'Account status', 'Properties', 'Created at']],
        'value' => ['label' => 'Reported job value', 'basis' => 'Completion reports submitted in this period, including disputed jobs. Values are fundi-reported invoice totals, not payment collected or platform revenue.', 'columns' => ['Job reference', 'Fundi', 'Client', 'Current job status', 'Reported value (KES)', 'Submitted at']],
    ];

    public function query(string $report, string $from, string $to): Builder
    {
        if ($report === 'outcomes') {
            return $this->metrics->outcomes($from, $to);
        }
        if ($report === 'performance') {
            return $this->metrics->performance($from, $to);
        }

        $query = match ($report) {
            'jobs' => Job::query()->with(['member', 'assignedCompany', 'category']),
            'fundis' => User::query()->where('role', 'tradie')->with('tradieCompany'),
            'clients' => User::query()->where('role', 'member')->withCount('properties'),
            'value' => JobCompletionReport::query()->with(['job.member', 'company']),
        };
        $date = $report === 'value' ? 'submitted_at' : 'created_at';

        // The demo stores and reads timestamps in its configured Africa/Nairobi timezone.
        return $query->where($date, '>=', CarbonImmutable::parse($from)->startOfDay())
            ->where($date, '<', CarbonImmutable::parse($to)->addDay()->startOfDay());
    }

    public function summary(string $from, string $to): array
    {
        return [
            'jobs' => $this->query('jobs', $from, $to)->count(),
            'fundis' => $this->query('fundis', $from, $to)->count(),
            'clients' => $this->query('clients', $from, $to)->count(),
            'reported_value_cents' => (int) $this->query('value', $from, $to)->sum('invoice_total_cents'),
        ];
    }

    public function row(string $report, Model $record): array
    {
        $cells = match ($report) {
            'outcomes' => [$record->area_name ?? 'Unavailable', $record->trade_name ?? 'Unavailable', (string) $record->total_jobs, (string) $record->completed_jobs, (string) $record->cancelled_jobs, (string) $record->disputed_jobs, (string) $record->unassigned_jobs, (string) $record->assigned_jobs],
            'performance' => $this->performanceCells($record),
            'jobs' => [$record->public_id, $this->name($record->member), $record->assignedCompany?->business_name ?? 'Unassigned', $record->category?->name ?? 'Unavailable', $this->status($record->status->value), $record->created_at->format('Y-m-d H:i:s')],
            'fundis' => [$this->name($record), $record->email, $record->tradieCompany && ! $record->tradieCompany->is_independent ? $record->tradieCompany->business_name : 'Independent', $this->status($record->status->value), $record->tradieCompany?->rating_count ? number_format($record->tradieCompany->rating_average, 2, '.', '') : 'Unrated', (string) ($record->tradieCompany?->rating_count ?? 0), $record->created_at->format('Y-m-d H:i:s')],
            'clients' => [$this->name($record), $record->email, $record->phone ?? '', $this->status($record->status->value), (string) $record->properties_count, $record->created_at->format('Y-m-d H:i:s')],
            'value' => [$record->job?->public_id ?? 'Unavailable', $record->company?->business_name ?? 'Unavailable', $this->name($record->job?->member), $this->status($record->job?->status?->value ?? 'unavailable'), $this->decimal($record->invoice_total_cents), $record->submitted_at->format('Y-m-d H:i:s')],
        };

        return ['id' => $record->id, 'cells' => $cells];
    }

    private function performanceCells(User $user): array
    {
        $company = $user->tradieCompany;
        $offered = (int) ($company?->period_offered ?? 0);
        $accepted = (int) ($company?->period_accepted ?? 0);
        $response = $company?->accepted_response_seconds;

        return [
            $this->name($user),
            $company && ! $company->is_independent ? $company->business_name : 'Independent',
            (string) $offered,
            (string) $accepted,
            (string) ($company?->period_declined ?? 0),
            (string) ($company?->period_expired ?? 0),
            $offered ? number_format($accepted / $offered * 100, 1, '.', '') : 'N/A',
            $response === null ? 'N/A' : number_format($response / 60, 1, '.', ''),
            (string) ($company?->period_completed ?? 0),
            $this->decimal((int) ($company?->period_value_cents ?? 0)),
            $company?->rating_count ? number_format($company->rating_average, 2, '.', '') : 'Unrated',
            (string) ($company?->rating_count ?? 0),
        ];
    }

    private function name(?User $user): string
    {
        return $user ? trim($user->first_name.' '.$user->last_name) : 'Unavailable';
    }

    private function status(string $status): string
    {
        return ucfirst(str_replace('_', ' ', $status));
    }

    private function decimal(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public function csvCell(string $value): string
    {
        // Quoting CSV alone does not prevent spreadsheet formula execution.
        return preg_match('/^[\s\x{FEFF}]*[=+@-]|^[\t\r\n]/u', $value) ? "'".$value : $value;
    }
}

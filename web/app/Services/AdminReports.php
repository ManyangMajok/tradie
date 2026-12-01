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
    public const DEFINITIONS = [
        'jobs' => ['label' => 'Jobs', 'basis' => 'Jobs created in this period. Status and assignment reflect their current state.', 'columns' => ['Job reference', 'Client', 'Assigned fundi', 'Trade', 'Status', 'Created at']],
        'fundis' => ['label' => 'Fundis', 'basis' => 'Fundi accounts created in this period, including independent fundis. Business details and ratings are current.', 'columns' => ['Fundi', 'Email', 'Business', 'Account status', 'Rating / 5', 'Reviews', 'Created at']],
        'clients' => ['label' => 'Clients', 'basis' => 'Client accounts created in this period. Account status and property counts are current.', 'columns' => ['Client', 'Email', 'Phone', 'Account status', 'Properties', 'Created at']],
        'value' => ['label' => 'Reported job value', 'basis' => 'Completion reports submitted in this period, including disputed jobs. Values are fundi-reported invoice totals, not payment collected or platform revenue.', 'columns' => ['Job reference', 'Fundi', 'Client', 'Current job status', 'Reported value (KES)', 'Submitted at']],
    ];

    public function query(string $report, string $from, string $to): Builder
    {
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
            'jobs' => [$record->public_id, $this->name($record->member), $record->assignedCompany?->business_name ?? 'Unassigned', $record->category?->name ?? 'Unavailable', $this->status($record->status->value), $record->created_at->format('Y-m-d H:i:s')],
            'fundis' => [$this->name($record), $record->email, $record->tradieCompany && ! $record->tradieCompany->is_independent ? $record->tradieCompany->business_name : 'Independent', $this->status($record->status->value), $record->tradieCompany?->rating_count ? number_format($record->tradieCompany->rating_average, 2, '.', '') : 'Unrated', (string) ($record->tradieCompany?->rating_count ?? 0), $record->created_at->format('Y-m-d H:i:s')],
            'clients' => [$this->name($record), $record->email, $record->phone ?? '', $this->status($record->status->value), (string) $record->properties_count, $record->created_at->format('Y-m-d H:i:s')],
            'value' => [$record->job?->public_id ?? 'Unavailable', $record->company?->business_name ?? 'Unavailable', $this->name($record->job?->member), $this->status($record->job?->status?->value ?? 'unavailable'), $this->decimal($record->invoice_total_cents), $record->submitted_at->format('Y-m-d H:i:s')],
        };

        return ['id' => $record->id, 'cells' => $cells];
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

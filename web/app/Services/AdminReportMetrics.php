<?php

namespace App\Services;

use App\Models\Job;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class AdminReportMetrics
{
    public function outcomes(string $from, string $to): Builder
    {
        // Each job belongs to one area/trade group. Closed and open buckets are disjoint.
        return Job::query()
            ->leftJoin('properties', 'properties.id', '=', 'jobs.property_id')
            ->leftJoin('suburbs', 'suburbs.id', '=', 'properties.suburb_id')
            ->leftJoin('tradie_categories', 'tradie_categories.id', '=', 'jobs.tradie_category_id')
            ->selectRaw('MIN(jobs.id) as id, suburbs.name as area_name, tradie_categories.name as trade_name, COUNT(*) as total_jobs')
            ->selectRaw("SUM(CASE WHEN jobs.status IN ('completed', 'confirmed') THEN 1 ELSE 0 END) as completed_jobs")
            ->selectRaw("SUM(CASE WHEN jobs.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_jobs")
            ->selectRaw("SUM(CASE WHEN jobs.status = 'disputed' THEN 1 ELSE 0 END) as disputed_jobs")
            ->selectRaw("SUM(CASE WHEN jobs.status NOT IN ('completed', 'confirmed', 'cancelled', 'disputed') AND jobs.assigned_tradie_company_id IS NULL THEN 1 ELSE 0 END) as unassigned_jobs")
            ->selectRaw("SUM(CASE WHEN jobs.status NOT IN ('completed', 'confirmed', 'cancelled', 'disputed') AND jobs.assigned_tradie_company_id IS NOT NULL THEN 1 ELSE 0 END) as assigned_jobs")
            ->where('jobs.created_at', '>=', CarbonImmutable::parse($from)->startOfDay())
            ->where('jobs.created_at', '<', CarbonImmutable::parse($to)->addDay()->startOfDay())
            ->groupBy('properties.suburb_id', 'suburbs.name', 'jobs.tradie_category_id', 'tradie_categories.name');
    }

    public function performance(string $from, string $to): Builder
    {
        $start = CarbonImmutable::parse($from)->startOfDay();
        $end = CarbonImmutable::parse($to)->addDay()->startOfDay();
        // Match the fundi portal: exclude pending/superseded offers, average accepted responses only.
        $offered = fn (Builder $query) => $query->where('offered_at', '>=', $start)
            ->where('offered_at', '<', $end)->whereNotIn('status', ['pending', 'superseded']);
        $accepted = fn (Builder $query) => $offered($query)->where('status', 'accepted');
        $completed = fn (Builder $query) => $query->where('submitted_at', '>=', $start)->where('submitted_at', '<', $end);

        // Independent subqueries avoid multiplying invoice totals by the number of offers.
        return User::query()->where('role', 'tradie')->where('created_at', '<', $end)
            ->with(['tradieCompany' => fn ($company) => $company
                ->withCount([
                    'offers as period_offered' => $offered,
                    'offers as period_accepted' => $accepted,
                    'offers as period_declined' => fn (Builder $query) => $offered($query)->where('status', 'declined'),
                    'offers as period_expired' => fn (Builder $query) => $offered($query)->where('status', 'expired'),
                    'completionReports as period_completed' => $completed,
                ])
                ->withAvg(['offers as accepted_response_seconds' => $accepted], 'response_time_seconds')
                ->withSum(['completionReports as period_value_cents' => $completed], 'invoice_total_cents'),
            ]);
    }
}

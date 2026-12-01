<?php

use App\Models\Job;
use App\Models\JobCompletionReport;
use App\Models\TradieCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
    $this->category = TradieCategory::factory()->create();
    $this->period = ['from' => '2026-11-01', 'to' => '2026-11-30'];
});

it('restricts reports and downloads to active admins', function () {
    foreach (['/admin/reports', '/admin/reports/export'] as $url) {
        $this->get($url)->assertRedirect('/login');
    }
    foreach (['member', 'tradie', 'admin'] as $role) {
        $user = User::factory()->create(['role' => $role, 'status' => $role === 'admin' ? 'suspended' : 'active']);
        foreach (['/admin/reports', '/admin/reports/export'] as $url) {
            $this->actingAs($user)->get($url)->assertForbidden();
        }
    }
});

it('sums reported value exactly using submission dates including both boundary days', function () {
    foreach (['2026-10-31 23:59:59' => 99999, '2026-11-01 00:00:00' => 10001, '2026-11-30 23:59:59' => 20002, '2026-12-01 00:00:00' => 88888] as $date => $cents) {
        JobCompletionReport::factory()->recycle($this->category)->create(['submitted_at' => $date, 'invoice_total_cents' => $cents]);
    }
    $this->actingAs($this->admin)->get('/admin/reports?'.http_build_query($this->period + ['report' => 'value']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Crud/Reports')
        ->where('summary.reported_value_cents', 30003)->where('records.total', 2)
        ->where('records.data.0.cells.4', '200.02')->where('records.data.1.cells.4', '100.01'));
});

it('filters jobs by creation date and preserves filters in pagination', function () {
    Job::factory()->recycle($this->category)->count(26)->create(['created_at' => '2026-11-15 12:00:00']);
    Job::factory()->recycle($this->category)->create(['created_at' => '2026-10-31 23:59:59']);
    $this->actingAs($this->admin)->get('/admin/reports?'.http_build_query($this->period))
        ->assertInertia(fn (Assert $page) => $page->where('summary.jobs', 26)->where('records.total', 26)
            ->has('records.data', 25)->where('records.next_page_url', fn ($url) => str_contains($url, 'from=2026-11-01')));
    $csv = $this->get('/admin/reports/export?'.http_build_query($this->period))->assertOk()->streamedContent();
    expect(substr_count($csv, 'JOB-'))->toBe(26);
});

it('includes independent fundis without a business and excludes deleted accounts', function () {
    User::factory()->tradie()->create(['first_name' => 'Independent', 'created_at' => '2026-11-01 00:00:00']);
    $deleted = User::factory()->tradie()->create(['created_at' => '2026-11-15']);
    $deleted->delete();
    User::factory()->create(['role' => 'member', 'created_at' => '2026-11-30 23:59:59']);
    $this->actingAs($this->admin)->get('/admin/reports?'.http_build_query($this->period + ['report' => 'fundis']))
        ->assertInertia(fn (Assert $page) => $page->where('summary.fundis', 1)->where('summary.clients', 1)
            ->where('records.total', 1)->where('records.data.0.cells.2', 'Independent'));
});

it('exports escaped text safely without credentials', function () {
    $user = User::factory()->create(['role' => 'member', 'first_name' => '=1+1', 'last_name' => 'A, "B"', 'phone' => '+254711123456', 'created_at' => '2026-11-15']);
    $response = $this->actingAs($this->admin)->get('/admin/reports/export?'.http_build_query($this->period + ['report' => 'clients']))->assertOk();
    $stream = fopen('php://temp', 'r+');
    fwrite($stream, $response->streamedContent());
    rewind($stream);
    fgetcsv($stream, escape: '');
    $row = fgetcsv($stream, escape: '');
    fclose($stream);
    expect($row[0])->toBe("'=1+1 A, \"B\"")
        ->and($row[2])->toBe("'+254711123456")
        ->and($response->streamedContent())->not->toContain($user->password);
});

it('rejects invalid report names and dates on both endpoints', function () {
    $this->actingAs($this->admin);
    foreach (['/admin/reports', '/admin/reports/export'] as $url) {
        $this->getJson($url.'?report=unknown')->assertUnprocessable()->assertJsonValidationErrors('report');
        $this->getJson($url.'?from=2026-02-30')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson($url.'?from=2026-11-30&to=2026-11-01')->assertUnprocessable()->assertJsonValidationErrors('to');
    }
});

it('shows an empty report with zero value and sensible default dates', function () {
    $this->travelTo(now()->setDate(2026, 11, 30));
    $this->actingAs($this->admin)->get('/admin/reports')->assertInertia(fn (Assert $page) => $page
        ->where('filters.from', '2026-11-01')->where('filters.to', '2026-11-30')
        ->where('summary.reported_value_cents', 0)->where('records.total', 0));
});

<?php

use App\Models\Job;
use App\Models\JobCompletionReport;
use App\Models\JobOffer;
use App\Models\Property;
use App\Models\Suburb;
use App\Models\TradieCategory;
use App\Models\TradieCompany;
use App\Models\User;
use Carbon\Carbon;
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

it('groups current job outcomes by area and trade without double counting', function () {
    $area = Suburb::factory()->create(['name' => 'Kilimani']);
    $property = Property::factory()->create(['suburb_id' => $area->id]);
    $company = TradieCompany::factory()->create();
    foreach (['completed', 'confirmed', 'cancelled', 'disputed', 'pending_dispatch', 'assigned', 'in_progress'] as $status) {
        Job::factory()->recycle($this->category)->create([
            'property_id' => $property->id, 'status' => $status,
            'created_at' => '2026-11-01 00:00:00',
            'assigned_tradie_company_id' => in_array($status, ['assigned', 'in_progress']) ? $company->id : null,
        ]);
    }
    Job::factory()->recycle($this->category)->create(['property_id' => $property->id, 'created_at' => '2026-12-01 00:00:00']);
    $expected = ['Kilimani', $this->category->name, '7', '2', '1', '1', '1', '2'];
    $query = http_build_query($this->period + ['report' => 'outcomes']);
    $this->actingAs($this->admin)->get('/admin/reports?'.$query)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('records.total', 1)->where('records.data.0.cells', $expected));
    $csv = $this->get('/admin/reports/export?'.$query)->assertOk()->streamedContent();
    $lines = preg_split('/\r?\n/', trim($csv));
    expect(str_getcsv($lines[1], escape: ''))->toBe($expected);
});

it('paginates grouped outcomes and exports every area', function () {
    for ($i = 0; $i < 26; $i++) {
        $area = Suburb::factory()->create(['name' => 'Report area '.$i]);
        $property = Property::factory()->create(['suburb_id' => $area->id]);
        Job::factory()->recycle($this->category)->create(['property_id' => $property->id, 'created_at' => '2026-11-30 23:59:59']);
    }
    $query = http_build_query($this->period + ['report' => 'outcomes']);
    $this->actingAs($this->admin)->get('/admin/reports?'.$query)->assertInertia(fn (Assert $page) => $page
        ->where('records.total', 26)->has('records.data', 25));
    $csv = $this->get('/admin/reports/export?'.$query)->assertOk()->streamedContent();
    expect(substr_count($csv, 'Report area '))->toBe(26);
});

it('calculates fundi performance from dated offers and completion reports without multiplying sums', function () {
    $user = User::factory()->tradie()->create(['first_name' => 'Amina', 'last_name' => 'Otieno', 'created_at' => '2026-10-01']);
    $company = TradieCompany::factory()->create(['owner_user_id' => $user->id, 'business_name' => 'Amina Repairs', 'rating_average' => 4.5, 'rating_count' => 2]);
    foreach (['accepted', 'accepted', 'declined', 'expired', 'offered', 'pending', 'superseded'] as $index => $status) {
        $offeredAt = $index === 1 ? '2026-11-30 23:59:59' : '2026-11-01 00:00:00';
        JobOffer::factory()->recycle($this->category)->create([
            'tradie_company_id' => $company->id, 'status' => $status,
            'offered_at' => $offeredAt,
            'accepted_at' => $status === 'accepted' ? Carbon::parse($offeredAt)->addMinutes($index === 0 ? 2 : 4) : null,
        ]);
    }
    foreach (['2026-10-31 23:59:59', '2026-12-01 00:00:00'] as $outside) {
        JobOffer::factory()->recycle($this->category)->accepted()->create(['tradie_company_id' => $company->id, 'offered_at' => $outside]);
        JobCompletionReport::factory()->recycle($this->category)->create(['tradie_company_id' => $company->id, 'submitted_by_user_id' => $user->id, 'submitted_at' => $outside, 'invoice_total_cents' => 99999]);
    }
    foreach (['2026-11-01 00:00:00' => 15001, '2026-11-30 23:59:59' => 20002] as $date => $cents) {
        JobCompletionReport::factory()->recycle($this->category)->create(['tradie_company_id' => $company->id, 'submitted_by_user_id' => $user->id, 'submitted_at' => $date, 'invoice_total_cents' => $cents]);
    }
    $expected = ['Amina Otieno', 'Amina Repairs', '5', '2', '1', '1', '40.0', '3.0', '2', '350.03', '4.50', '2'];
    $query = http_build_query($this->period + ['report' => 'performance']);
    $this->actingAs($this->admin)->get('/admin/reports?'.$query)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('records.total', 1)->where('records.data.0.cells', $expected));
    $csv = $this->get('/admin/reports/export?'.$query)->assertOk()->streamedContent();
    $lines = preg_split('/\r?\n/', trim($csv));
    expect(str_getcsv($lines[1], escape: ''))->toBe($expected)
        ->and($lines[0])->not->toContain('Africa/Nairobi');
});

it('shows no-activity fundis without inventing rates and excludes accounts added after the period', function () {
    User::factory()->tradie()->create(['first_name' => 'Solo', 'last_name' => 'Fundi', 'created_at' => '2026-01-01']);
    User::factory()->tradie()->create(['created_at' => '2026-12-01']);
    $query = http_build_query($this->period + ['report' => 'performance']);
    $this->actingAs($this->admin)->get('/admin/reports?'.$query)->assertInertia(fn (Assert $page) => $page
        ->where('records.total', 1)
        ->where('records.data.0.cells', ['Solo Fundi', 'Independent', '0', '0', '0', '0', 'N/A', 'N/A', '0', '0.00', 'Unrated', '0']));
});

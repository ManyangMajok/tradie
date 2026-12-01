<?php

namespace App\Http\Requests\Admin;

use App\Services\AdminReports;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-records') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'report' => $this->input('report', 'jobs'),
            'from' => $this->input('from', now()->subDays(29)->toDateString()),
            'to' => $this->input('to', now()->toDateString()),
        ]);
    }

    public function rules(): array
    {
        return [
            'report' => ['required', Rule::in(array_keys(AdminReports::DEFINITIONS))],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }
}

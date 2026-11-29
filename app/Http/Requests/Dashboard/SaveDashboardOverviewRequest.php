<?php

declare(strict_types=1);

namespace App\Http\Requests\Dashboard;

use App\Services\Dashboard\DashboardPeriod;
use App\Services\Dashboard\OverviewWidgetValidator;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class SaveDashboardOverviewRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('view', $this->route('profile'));
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'layout_id' => ['sometimes', 'integer', 'min:1'],
            'expected_revision' => ['required', 'integer', 'min:1'],
            'period' => ['required', Rule::enum(DashboardPeriod::class)],
            'widgets' => ['present', 'array', 'list', 'max:'.OverviewWidgetValidator::MAX_WIDGETS],
        ];
    }
}

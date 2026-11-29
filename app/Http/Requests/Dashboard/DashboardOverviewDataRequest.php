<?php

declare(strict_types=1);

namespace App\Http\Requests\Dashboard;

use App\Http\Requests\Concerns\ResolvesLocalCalendar;
use App\Services\Dashboard\DashboardPeriod;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class DashboardOverviewDataRequest extends FormRequest
{
    use ResolvesLocalCalendar;

    public function authorize(): Response
    {
        return Gate::inspect('view', $this->route('profile'));
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return $this->timezoneRules() + [
            'layout_id' => ['sometimes', 'integer', 'min:1'],
            'revision' => ['required', 'integer', 'min:1'],
            'period' => ['required', Rule::enum(DashboardPeriod::class)],
        ];
    }
}

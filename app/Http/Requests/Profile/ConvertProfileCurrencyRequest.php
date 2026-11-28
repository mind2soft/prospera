<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile;

use App\Models\FinancialProfile;
use App\Support\CurrencyConversionRate;
use App\Support\ProfileCurrency;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class ConvertProfileCurrencyRequest extends FormRequest
{
    public function authorize(): Response
    {
        $profile = $this->route('profile');

        return $profile instanceof FinancialProfile
            ? Gate::inspect('manage', $profile)
            : Response::denyAsNotFound();
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'currency' => ['required', 'string', Rule::in(ProfileCurrency::SUPPORTED)],
            'currency_revision' => ['required', 'integer:strict', 'min:0'],
            'rate' => ['required', 'string', 'regex:'.CurrencyConversionRate::PATTERN],
            'confirmed' => ['required', 'accepted'],
        ];
    }
}

<?php

namespace App\Http\Requests\Profile;

use App\Support\ProfileCurrency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFinancialProfileRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'currency' => ['sometimes', 'required', 'string', Rule::in(ProfileCurrency::SUPPORTED)],
        ];
    }
}

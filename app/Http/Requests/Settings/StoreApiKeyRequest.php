<?php

namespace App\Http\Requests\Settings;

use App\Api\ApiScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creating an API key (issue #148): an optional label, at least one scope
 * from the frozen vocabulary (distinct — duplicates carry no extra power),
 * and an optional expiry date. The date keeps the entitlement-grant
 * semantics: a key granted an expiry day stays valid through the end of
 * that day.
 */
class StoreApiKeyRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:255'],
            'scopes' => ['required', 'array', 'min:1'],
            // distinct lives on the items: on the array attribute it would
            // compare the whole array against leaf values and never fire.
            'scopes.*' => ['distinct', Rule::enum(ApiScope::class)],
            'expires_on' => ['nullable', 'date', 'after_or_equal:today'],
        ];
    }
}

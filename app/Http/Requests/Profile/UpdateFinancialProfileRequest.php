<?php

namespace App\Http\Requests\Profile;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Renaming a profile (owner only).
 */
class UpdateFinancialProfileRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('update', $this->route('profile'));
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:255'], 'currency' => ['missing']];
    }
}

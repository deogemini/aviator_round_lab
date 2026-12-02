<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RoundFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'colour' => ['nullable', 'in:blue,purple,pink'],
            'min_multiplier' => ['nullable', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'max_multiplier' => ['nullable', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'colour.in' => 'Colour must be blue, purple or pink.',
            'min_multiplier.regex' => 'Minimum multiplier must be a number with up to two decimals.',
            'max_multiplier.regex' => 'Maximum multiplier must be a number with up to two decimals.',
        ];
    }
}

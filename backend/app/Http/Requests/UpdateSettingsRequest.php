<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSettingsRequest extends FormRequest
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
            'display_timezone' => ['sometimes', 'timezone:all'],
            'lookback_rounds' => ['sometimes', 'integer', 'min:20', 'max:5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'display_timezone.timezone' => 'Choose a valid IANA timezone, for example Africa/Dar_es_Salaam.',
            'lookback_rounds.min' => 'Lookback must be at least 20 rounds.',
            'lookback_rounds.max' => 'Lookback cannot exceed 5000 rounds.',
        ];
    }
}

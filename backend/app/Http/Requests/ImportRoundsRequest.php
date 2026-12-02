<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportRoundsRequest extends FormRequest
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
            'label' => ['required', 'string', 'min:2', 'max:80'],
            'text' => ['required', 'string', 'max:40000'],
            'order' => ['required', 'in:newest_first,oldest_first'],
            'continues_previous' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'label.required' => 'Give this history a name, e.g. "SportPesa Aviator".',
            'text.required' => 'Paste the multipliers, e.g. 9.72x 1.89x 1.40x.',
            'order.in' => 'Choose whether the newest round is first or last.',
        ];
    }
}

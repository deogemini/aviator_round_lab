<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreRuleVersionRequest extends FormRequest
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
            'params' => ['required', 'array'],
            'enabled' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * New params must use exactly the keys of the rule's current params, so a version cannot
     * silently drop a definition.
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $defaults = config('lab.rules.'.$this->route('code').'.params');

            if ($defaults === null || ! is_array($this->input('params'))) {
                return;
            }

            $missing = array_diff(array_keys($defaults), array_keys($this->input('params')));
            $unknown = array_diff(array_keys($this->input('params')), array_keys($defaults));

            if ($missing !== []) {
                $validator->errors()->add('params', 'Missing parameters: '.implode(', ', $missing).'.');
            }

            if ($unknown !== []) {
                $validator->errors()->add('params', 'Unknown parameters: '.implode(', ', $unknown).'.');
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'params.required' => 'Provide the full parameter set for the new version.',
            'enabled.required' => 'State whether the new version is enabled.',
        ];
    }
}

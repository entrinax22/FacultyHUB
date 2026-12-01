<?php

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

class ProfileUpdateRequest extends FormRequest
{
    use ProfileValidationRules;

    /**
     * Reject fields outside the profile name fields.
     */
    protected function withValidator($validator): void
    {
        $allowed = ['first_name', 'middle_name', 'last_name'];

        $validator->after(function ($validator) use ($allowed): void {
            foreach (array_diff(array_keys($this->validationData()), $allowed) as $field) {
                $validator->errors()->add($field, 'This field cannot be updated here.');
            }
        });
    }

    /**
     * Exclude Laravel's method-spoofing control parameter from profile data.
     */
    public function validationData(): array
    {
        return Arr::except(parent::validationData(), ['_method']);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->profileRules($this->user()->id);
    }
}

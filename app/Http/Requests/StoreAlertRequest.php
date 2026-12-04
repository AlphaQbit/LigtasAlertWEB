<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAlertRequest extends FormRequest
{
    /**
     * The alert sender must be authenticated so the alert is tied to their account.
     * This prevents anonymous alerts and ensures ownership for status reading.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $finiteNumber = static function (string $attribute, mixed $value, Closure $fail): void {
            // Reject underflow too: PostgreSQL parses the original numeric string on insert.
            if (! is_numeric($value) || filter_var($value, FILTER_VALIDATE_FLOAT) === false) {
                $fail('The :attribute must be a finite number.');
            }
        };
        $withoutCoordinates = $this->input('latitude') === null && $this->input('longitude') === null;

        return [
            'facility' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'max:255'],
            'location' => ['required', 'string', 'max:255'],
            'details' => ['nullable', 'string', 'max:2000'],
            'latitude' => [
                'bail', 'nullable', 'required_with:longitude,location_accuracy,location_source',
                'numeric', $finiteNumber, 'between:-90,90',
            ],
            'longitude' => [
                'bail', 'nullable', 'required_with:latitude,location_accuracy,location_source',
                'numeric', $finiteNumber, 'between:-180,180',
            ],
            'location_accuracy' => [
                'bail', 'nullable', 'numeric', $finiteNumber, 'gt:0',
                Rule::prohibitedIf($withoutCoordinates || $this->input('location_source') === 'manual_pin'),
            ],
            'location_source' => [
                'bail', 'nullable', 'required_with:latitude,longitude', 'string', 'in:gps,manual_pin',
                Rule::prohibitedIf($withoutCoordinates),
            ],
        ];
    }

    /**
     * Merge the authenticated user's ID into the validated data.
     */
    public function validated($key = null, $default = null): array
    {
        $validated = parent::validated($key, $default);

        if ($key === null) {
            $validated['user_id'] = $this->user()->id;
        }

        return $validated;
    }
}

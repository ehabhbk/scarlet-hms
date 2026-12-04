<?php

namespace App\Domains\Encounters\Requests;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEncounterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(Permissions::ENCOUNTERS_UPDATE) ?? false;
    }

    public function rules(): array
    {
        return [
            'chief_complaint' => ['sometimes', 'nullable', 'string', 'max:500'],
            'history' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'history_data' => ['sometimes', 'nullable', 'array'],
            'history_data.current_complaint' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'history_data.current_illness' => ['sometimes', 'nullable', 'array'],
            'history_data.current_illness.*' => ['nullable', 'string', 'max:2000'],
            'history_data.previous_illness' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'history_data.surgical_history' => ['sometimes', 'nullable', 'array'],
            'history_data.surgical_history.*' => ['nullable', 'string', 'max:2000'],
            'history_data.drug_history' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'history_data.allergies' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'history_data.family_history' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'history_data.social_history' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'examination' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'examination_data' => ['sometimes', 'nullable', 'array'],
            'examination_data.*' => ['nullable', 'string', 'max:2000'],
            'assessment' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'plan' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'disposition' => ['sometimes', 'nullable', 'string', 'max:50'],
            'doctor_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'status' => ['sometimes', Rule::in(['open', 'in_progress', 'completed'])],
        ];
    }
}

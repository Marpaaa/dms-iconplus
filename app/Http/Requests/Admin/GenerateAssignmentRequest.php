<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GenerateAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('generateAssignment');
    }

    public function rules(): array
    {
        return [
            'kantor_perwakilan_id' => ['required', Rule::exists('kantor_perwakilan', 'id')],
            'officer_ids' => ['required', 'array', 'min:1'],
            'officer_ids.*' => ['required', 'integer', 'exists:officers,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'officer_ids.required' => 'Centang minimal satu petugas dulu, baru pencet Generate Tugas.',
            'officer_ids.min' => 'Centang minimal satu petugas dulu, baru pencet Generate Tugas.',
        ];
    }
}

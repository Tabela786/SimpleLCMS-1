<?php

namespace App\Http\Requests\Matter;

use App\Models\Matter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMatterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $firmId = $this->user()?->firm_id;

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'status' => ['sometimes', Rule::in(Matter::ALL_STATUSES)],
            'priority' => ['sometimes', 'in:low,medium,high'],
            'practice_area' => ['sometimes', 'in:conveyancing,family_law,litigation,employment,wills_probate,corporate,immigration,criminal,personal_injury,discrimination,civil_litigation,custom,sar'],
            'fee_arrangement' => ['sometimes', 'in:hourly_rate,fixed_fee,contingency,retainer'],
            'opened_at' => ['nullable', 'date'],
            'responsible_user_id' => ['sometimes', 'uuid', Rule::exists('users', 'id')->where(fn ($q) => $q->where('firm_id', $firmId))],
            'assignee_ids' => ['nullable', 'array'],
            'assignee_ids.*' => ['uuid', Rule::exists('users', 'id')->where(fn ($q) => $q->where('firm_id', $firmId))],
            'court' => ['nullable', 'string', 'max:255'],
            'court_reference' => ['nullable', 'string', 'max:100'],
            'custom_fields' => ['nullable', 'array'],
            'custom_fields.hourly_rate' => ['nullable', 'numeric', 'min:0'],
            'custom_fields.fixed_amount' => ['nullable', 'numeric', 'min:0'],
            'custom_fields.contingency_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'custom_fields.retainer_amount' => ['nullable', 'numeric', 'min:0'],
            'custom_fields.retainer_replenish' => ['nullable', 'numeric', 'min:0'],
            'custom_fields.fee_notes' => ['nullable', 'string', 'max:500'],
            'custom_fields.custom_practice_area' => ['required_if:practice_area,custom', 'nullable', 'string', 'max:100'],
        ];
    }
}

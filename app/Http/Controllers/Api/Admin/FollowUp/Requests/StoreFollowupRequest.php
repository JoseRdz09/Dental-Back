<?php

namespace App\Http\Controllers\Api\Admin\FollowUp\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFollowupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // la autenticación ya la hace auth:sanctum
    }

    public function rules(): array
    {
        return [
            'patient_id' => ['required', 'integer'],
            'channel' => ['required', Rule::in(['whatsapp', 'call'])],
            'outcome' => ['required', Rule::in(['contacted', 'no_answer', 'scheduled', 'declined', 'wrong_number'])],
            'notes' => ['nullable', 'string', 'max:2000'],

            // Volver a contactar: una fecha exacta O "en X días" (no ambas)
            'next_followup_at' => ['nullable', 'date', 'after_or_equal:today', 'prohibits:remind_in_days'],
            'remind_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],

            // Ya no molestar
            'do_not_contact' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'patient_id.required' => 'Falta el paciente.',
            'channel.in' => 'Canal no válido.',
            'outcome.in' => 'Resultado no válido.',
            'next_followup_at.after_or_equal' => 'La fecha del próximo seguimiento no puede ser pasada.',
            'next_followup_at.prohibits' => 'Usa una fecha o un número de días, no ambos.',
            'remind_in_days.min' => 'Los días deben ser al menos 1.',
        ];
    }
}
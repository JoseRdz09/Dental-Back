<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\WhatsApp;

use App\Http\Controllers\Api\Admin\Concerns\ResolvesClinic;
use App\Http\Controllers\Api\Admin\WhatsApp\Services\WhatsAppMessageBuilder;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\WhatsappMessageLog;
use App\Models\WhatsappTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WhatsAppController extends Controller
{
    use ResolvesClinic;

    private const CATEGORIES = ['follow_up', 'reminder', 'confirmation', 'reactivation', 'payment', 'custom'];

    public function __construct(private readonly WhatsAppMessageBuilder $builder)
    {
    }

    /**
     * Plantillas activas de la clínica, filtrables por categoría.
     */
    public function templates(Request $request): JsonResponse
    {
        $clinic = $this->clinic($request);

        $filters = $request->validate([
            'category' => ['nullable', Rule::in(self::CATEGORIES)],
        ]);

        $templates = WhatsappTemplate::query()
            ->where('clinic_id', $clinic->id)
            ->where('is_active', true)
            ->when($filters['category'] ?? null, fn ($q, $c) => $q->where('category', $c))
            ->orderBy('name')
            ->get(['id', 'name', 'category','body']);

        return response()->json(['data' => $templates, 'meta' => ['clinic_name' => $clinic->name],]);
    }

    /**
     * Renderiza la plantilla para un paciente (y cita opcional),
     * registra la apertura y devuelve el link de WhatsApp.
     */
    public function link(Request $request): JsonResponse
    {
        $clinic = $this->clinic($request);

        $data = $request->validate([
            'patient_id' => [
                'required', 'integer',
                Rule::exists('patients', 'id')->where(
                    fn ($q) => $q->where('clinic_id', $clinic->id)->whereNull('deleted_at')
                ),
            ],
            'template_id' => [
                'nullable', 'integer',
                Rule::exists('whatsapp_templates', 'id')->where(
                    fn ($q) => $q->where('clinic_id', $clinic->id)->where('is_active', true)
                ),
            ],
            'category' => ['nullable', Rule::in(self::CATEGORIES)], // solo se usa sin plantilla
            'appointment_id' => [
                'nullable', 'integer',
                Rule::exists('appointments', 'id')->where(
                    fn ($q) => $q
                        ->where('clinic_id', $clinic->id)
                        ->where('patient_id', $request->input('patient_id'))
                ),
            ],
        ]);

        $patient = Patient::query()->where('clinic_id', $clinic->id)->findOrFail($data['patient_id']);

        if ($patient->do_not_contact) {
            throw ValidationException::withMessages([
                'patient_id' => ['El paciente pidió no ser contactado.'],
            ]);
        }

        $phone = $this->builder->normalizePhone($patient->phone);

        if (! $phone) {
            throw ValidationException::withMessages([
                'patient_id' => ['El paciente no tiene un teléfono válido para WhatsApp.'],
            ]);
        }

        $template = ! empty($data['template_id'])
            ? WhatsappTemplate::query()->where('clinic_id', $clinic->id)->findOrFail($data['template_id'])
            : null;

        $appointment = ! empty($data['appointment_id'])
            ? Appointment::query()
                ->where('clinic_id', $clinic->id)
                ->where('patient_id', $patient->id)
                ->with('dentist:id,name')
                ->findOrFail($data['appointment_id'])
            : null;

        // Sin plantilla = chat vacío, la recepcionista escribe a mano.
        $message = $template
            ? $this->builder->render($template->body, $this->variables($clinic, $patient, $appointment))
            : null;

        WhatsappMessageLog::create([
            'clinic_id' => $clinic->id,
            'patient_id' => $patient->id,
            'appointment_id' => $appointment?->id,
            'template_id' => $template?->id,
            'user_id' => $request->user()->id,
            'phone' => $phone,
            'message' => $message ?? '',
            'opened_at' => now(),
            'category' => $template?->category ?? ($data['category'] ?? 'follow_up'),
        ]);

        return response()->json([
            'data' => [
                'url' => $this->builder->url($phone, $message),
                'message' => $message,
            ],
        ]);
    }

    private function variables(Clinic $clinic, Patient $patient, ?Appointment $appointment): array
    {
        $vars = [
            'patient_name' => $patient->first_name,
            'patient_full_name' => trim($patient->first_name . ' ' . $patient->last_name),
            'clinic_name' => $clinic->name,
        ];

        if ($appointment) {
            $tz = $this->clinicTimezone($clinic);
            $start = $appointment->start_at->copy()->setTimezone($tz)->locale('es');

            $date = $start->isoFormat('dddd D [de] MMMM');
            $time = $start->format('H:i');

            $vars += [
                'date' => $date,
                'time' => $time,
                'appointment_date' => $date,
                'appointment_time' => $time,
                'dentist' => $appointment->dentist?->name ?? 'nuestro equipo',
            ];
        }

        return $vars;
    }
}
<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Patient\RecordMedical;

use App\Http\Controllers\Api\Admin\Appointment\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Patient;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientRecordController extends Controller
{
    /**
     * Expediente completo de un paciente.
     * GET /api/patients/{patient}/record
     */
    public function show(Request $request, Patient $patient): JsonResponse
    {
        $clinic = Clinic::query()
            ->whereKey($patient->clinic_id)
            ->whereHas('users', fn ($q) => $q->where('users.id', $request->user()->id))
            ->firstOr(fn () => abort(403, 'No tienes acceso a este paciente.'));

        $appointments = Appointment::query()
            ->where('clinic_id', $clinic->id)
            ->where('patient_id', $patient->id)
            ->with([
                'dentist:id,name',
                'items:id,appointment_id,type,description,quantity,unit_price,total',
                'payments' => fn ($q) => $q->where('status', 'completed')->orderBy('created_at'),
            ])
            ->orderByDesc('start_at')
            ->get()
            ->map(fn (Appointment $a) => $this->presentAppointment($a));

        // Solo las citas completadas cuentan como atención realizada y cobrable.
        $completed = $appointments->where('status', AppointmentStatus::Completed->value);

        $birth = $patient->birth_date
            ? CarbonImmutable::parse($patient->birth_date)
            : null;

        return response()->json([
            'clinic' => [
                'name' => $clinic->name,
                'timezone' => $clinic->timezone ?: config('app.timezone', 'UTC'),
            ],
            'patient' => [
                ...$patient->only([
                    'id', 'record_clinical', 'first_name', 'last_name', 'phone', 'gender',
                    'address', 'emergency_contact_name', 'emergency_contact_phone',
                    'status', 'notes',
                ]),
                'birth_date' => $birth?->format('Y-m-d'),
                'age' => $birth?->age,
                'created_at' => $patient->created_at?->toIso8601String(),
            ],
            'summary' => [
                'appointments' => $appointments->count(),
                'completed' => $completed->count(),
                'charged' => $completed->sum('total_cents') / 100,
                'paid' => $completed->sum('paid_cents') / 100,
                'balance' => $completed->sum(
                    fn (array $a) => max($a['total_cents'] - $a['paid_cents'], 0)
                ) / 100,
            ],
            'appointments' => $appointments->values(),
        ]);
    }

    private function presentAppointment(Appointment $a): array
    {
        $cents = fn ($value): int => (int) round(((float) $value) * 100);

        return [
            'id' => $a->id,
            'title' => $a->title,
            'status' => $a->status instanceof AppointmentStatus ? $a->status->value : $a->status,
            'start_at' => CarbonImmutable::parse($a->start_at)->toIso8601String(),
            'notes' => $a->notes,
            'dentist' => $a->dentist?->name,
            'items' => $a->items->map->only([
                'id', 'type', 'description', 'quantity', 'unit_price', 'total',
            ])->values(),
            'payments' => $a->payments->map(fn ($p) => [
                'id' => $p->id,
                'amount' => (float) $p->amount,
                'method' => $p->method,
                'reference' => $p->reference,
                'date' => $p->created_at?->toIso8601String(),
            ])->values(),
            'total_cents' => $a->items->sum(fn ($i) => $cents($i->total)),
            'paid_cents' => $a->payments->sum(fn ($p) => $cents($p->amount)),
        ];
    }
}
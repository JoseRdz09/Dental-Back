<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Notification;

use App\Http\Controllers\Api\Admin\Appointment\Enums\AppointmentStatus;
use App\Http\Controllers\Api\Admin\Concerns\ResolvesClinic;
use App\Http\Controllers\Api\Admin\WhatsApp\Services\WhatsAppMessageBuilder;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Clinic;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class NotificationController extends Controller
{
    use ResolvesClinic;

    /** Solo se consideran citas dentro de este horizonte (usa el índice y evita ruido). */
    private const HORIZON_DAYS = 30;

    private const DEFAULT_REMINDER_HOURS = 3;

    private const URGENT_MINUTES = 24 * 60;

    public function __construct(private readonly WhatsAppMessageBuilder $whatsapp)
    {
    }

    /* =====================================================================
     |  ENDPOINTS
     | ===================================================================== */

    /**
     * Contadores para los badges / pestañas del módulo.
     */
    public function summary(Request $request): JsonResponse
    {
        $clinic = $this->clinic($request);

        $params = $request->validate([
            'hours' => ['nullable', 'integer', 'min:1', 'max:24'],
        ]);

        $now = CarbonImmutable::now()->utc();
        $hours = (int) ($params['hours'] ?? self::DEFAULT_REMINDER_HOURS);

        return response()->json([
            'data' => [
                'confirmations' => $this->confirmationsQuery($clinic, $now)->count(),
                'reminders_tomorrow' => $this->remindersQuery($clinic, $now, 'tomorrow', $hours, true)->count(),
                'reminders_upcoming' => $this->remindersQuery($clinic, $now, 'upcoming', $hours, true)->count(),
                'unconfirmed' => $this->unconfirmedQuery($clinic, $now, null)->count(),
            ],
        ]);
    }

    /**
     * 1. Citas pendientes a las que aún no se les pide confirmación.
     */
    public function confirmations(Request $request): JsonResponse
    {
        $clinic = $this->clinic($request);
        $params = $request->validate($this->paginationRules());
        $now = CarbonImmutable::now()->utc();

        return $this->respond($this->confirmationsQuery($clinic, $now), $clinic, $now, $params);
    }

    /**
     * 2. Recordatorios de citas confirmadas.
     *
     * window = tomorrow | upcoming (próximas `hours` horas)
     * only_unsent = true (por defecto) oculta las que ya tienen recordatorio.
     */
    public function reminders(Request $request): JsonResponse
    {
        $clinic = $this->clinic($request);

        $params = $request->validate([
            ...$this->paginationRules(),
            'window' => ['required', 'in:tomorrow,upcoming'],
            'hours' => ['nullable', 'integer', 'min:1', 'max:24'],
            'only_unsent' => ['nullable', 'boolean'],
        ]);

        $now = CarbonImmutable::now()->utc();

        $query = $this->remindersQuery(
            $clinic,
            $now,
            $params['window'],
            (int) ($params['hours'] ?? self::DEFAULT_REMINDER_HOURS),
            $request->boolean('only_unsent', true),
        );

        return $this->respond($query, $clinic, $now, $params);
    }

    /**
     * 3. Citas pendientes que ya fueron contactadas y siguen sin confirmar.
     *
     * within_hours (opcional): solo las que empiezan en las próximas N horas.
     */
    public function unconfirmed(Request $request): JsonResponse
    {
        $clinic = $this->clinic($request);

        $params = $request->validate([
            ...$this->paginationRules(),
            'within_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
        ]);

        $now = CarbonImmutable::now()->utc();

        $query = $this->unconfirmedQuery(
            $clinic,
            $now,
            isset($params['within_hours']) ? (int) $params['within_hours'] : null,
        );

        return $this->respond($query, $clinic, $now, $params);
    }

    /* =====================================================================
     |  CONSULTAS (una sola definición por sección, usada por lista y contador)
     | ===================================================================== */

    private function baseQuery(Clinic $clinic, AppointmentStatus $status, CarbonImmutable $now): Builder
    {
        return Appointment::query()
            ->where('clinic_id', $clinic->id)
            ->where('status', $status->value)
            ->where('start_at', '>', $now)
            ->where('start_at', '<', $now->addDays(self::HORIZON_DAYS));
    }

    private function hasLog(Builder $query, string $category, bool $exists): Builder
    {
        $constraint = fn ($logs) => $logs->where('category', $category);

        return $exists
            ? $query->whereHas('whatsappLogs', $constraint)
            : $query->whereDoesntHave('whatsappLogs', $constraint);
    }

    private function confirmationsQuery(Clinic $clinic, CarbonImmutable $now): Builder
    {
        return $this->hasLog(
            $this->baseQuery($clinic, AppointmentStatus::Pending, $now),
            'confirmation',
            exists: false
        );
    }

    private function unconfirmedQuery(Clinic $clinic, CarbonImmutable $now, ?int $withinHours): Builder
    {
        $query = $this->hasLog(
            $this->baseQuery($clinic, AppointmentStatus::Pending, $now),
            'confirmation',
            exists: true
        );

        return $withinHours
            ? $query->where('start_at', '<=', $now->addHours($withinHours))
            : $query;
    }

    private function remindersQuery(
        Clinic $clinic,
        CarbonImmutable $now,
        string $window,
        int $hours,
        bool $onlyUnsent
    ): Builder {
        $query = $this->baseQuery($clinic, AppointmentStatus::Confirmed, $now);

        if ($window === 'tomorrow') {
            // "Mañana" según la zona horaria de la clínica.
            $localNow = $now->setTimezone($this->clinicTimezone($clinic));

            $query
                ->where('start_at', '>=', $localNow->addDay()->startOfDay()->utc())
                ->where('start_at', '<', $localNow->addDays(2)->startOfDay()->utc());
        } else {
            $query->where('start_at', '<=', $now->addHours($hours));
        }

        return $onlyUnsent
            ? $this->hasLog($query, 'reminder', exists: false)
            : $query;
    }

    /* =====================================================================
     |  RESPUESTA
     | ===================================================================== */

    private function paginationRules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    private function respond(Builder $query, Clinic $clinic, CarbonImmutable $now, array $params): JsonResponse
    {
        $page = $query
            ->select(['id', 'clinic_id', 'patient_id', 'dentist_user_id', 'title', 'start_at', 'end_at', 'status'])
            ->with(['patient:id,first_name,last_name,phone', 'dentist:id,name'])
            ->withCount([
                'whatsappLogs as confirmation_contacts' => fn ($q) => $q->where('category', 'confirmation'),
                'whatsappLogs as reminder_contacts' => fn ($q) => $q->where('category', 'reminder'),
            ])
            ->withMax('whatsappLogs as last_contacted_at', 'opened_at')
            ->orderBy('start_at')
            ->paginate((int) ($params['per_page'] ?? 20));

        $countryCode = (string) ($clinic->phone_country_code ?? '52');

        $rows = $page->getCollection()->map(function (Appointment $a) use ($now, $countryCode) {
            $minutes = (int) $now->diffInMinutes($a->start_at);

            return [
                'appointment_id' => $a->id,
                'status' => $a->status instanceof AppointmentStatus ? $a->status->value : $a->status,
                'start_at' => $a->start_at->toIso8601String(),
                'end_at' => $a->end_at->toIso8601String(),
                'minutes_until' => $minutes,
                'is_urgent' => $minutes <= self::URGENT_MINUTES,
                'patient' => [
                    'id' => $a->patient_id,
                    'name' => $a->patient
                        ? trim($a->patient->first_name . ' ' . $a->patient->last_name)
                        : null,
                    'phone' => $a->patient?->phone,
                    'has_whatsapp' => $this->whatsapp->normalizePhone($a->patient?->phone, $countryCode) !== null,
                ],
                'dentist' => $a->dentist ? ['id' => $a->dentist->id, 'name' => $a->dentist->name] : null,
                'confirmation_contacts' => (int) $a->confirmation_contacts,
                'reminder_contacts' => (int) $a->reminder_contacts,
                'last_contacted_at' => $a->last_contacted_at
                    ? Carbon::parse($a->last_contacted_at)->toIso8601String()
                    : null,
            ];
        });

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'timezone' => $this->clinicTimezone($clinic),
            ],
        ]);
    }
}
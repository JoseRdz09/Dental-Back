<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Notification;

use App\Http\Controllers\Api\Admin\Appointment\Enums\AppointmentStatus;
use App\Http\Controllers\Api\Admin\Concerns\ResolvesClinic;
use App\Http\Controllers\Api\Admin\WhatsApp\Services\WhatsAppMessageBuilder;
use App\Http\Controllers\Api\Admin\Appointment\Enums\AppointmentStatus as Status;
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

    /** Citas futuras: solo dentro de este horizonte (usa el índice y evita ruido). */
    private const HORIZON_DAYS = 30;

    /** Citas pasadas (completadas / canceladas): cuántos días hacia atrás. */
    private const PAST_DAYS = 7;

    private const DEFAULT_REMINDER_HOURS = 3;

    private const URGENT_MINUTES = 24 * 60;

    /**
     * Pestaña => estado de la cita, categoría del mensaje (la que se guarda en
     * el log de WhatsApp), rango de fechas y orden.
     */
    private const TABS = [
        'pending'   => ['status' => Status::Pending,   'category' => 'confirmation', 'range' => 'future', 'order' => 'asc'],
        'confirmed' => ['status' => Status::Confirmed, 'category' => 'reminder',     'range' => 'future', 'order' => 'asc'],
        'completed' => ['status' => Status::Completed, 'category' => 'thank_you',    'range' => 'past',   'order' => 'desc'],
        'cancelled' => ['status' => Status::Cancelled, 'category' => 'reschedule',   'range' => 'any',    'order' => 'desc'],
    ];

    public function __construct(private readonly WhatsAppMessageBuilder $whatsapp)
    {
    }

    /* =====================================================================
     |  ENDPOINTS
     | ===================================================================== */

    /**
     * Contadores para los badges de las pestañas.
     */
    public function summary(Request $request): JsonResponse
    {
        $clinic = $this->clinic($request);
        $now = CarbonImmutable::now()->utc();

        $data = [];
        foreach (array_keys(self::TABS) as $tab) {
            $data[$tab] = $this->tabQuery($clinic, $now, $tab, onlyUnsent: true)->count();
        }

        return response()->json(['data' => $data]);
    }

    /**
     * Lista de citas de una pestaña: pending | confirmed | completed | cancelled.
     *
     * only_unsent (default true): oculta las que ya recibieron el mensaje de la pestaña.
     * window (solo confirmed):    all | tomorrow | upcoming (próximas `hours` horas).
     */
    public function index(Request $request, string $tab): JsonResponse
    {
        abort_unless(isset(self::TABS[$tab]), 404);

        $clinic = $this->clinic($request);

        // La query string llega como texto ("true"/"false"); la regla `boolean`
        // de Laravel solo acepta true/false/1/0, así que se normaliza antes.
        if ($request->has('only_unsent')) {
            $request->merge([
                'only_unsent' => filter_var(
                    $request->input('only_unsent'),
                    FILTER_VALIDATE_BOOLEAN,
                    FILTER_NULL_ON_FAILURE
                ),
            ]);
        }

        $params = $request->validate([
            ...$this->paginationRules(),
            'only_unsent' => ['nullable', 'boolean'],
            'window'      => ['nullable', 'in:all,tomorrow,upcoming'],
            'hours'       => ['nullable', 'integer', 'min:1', 'max:24'],
        ]);

        $now = CarbonImmutable::now()->utc();

        $query = $this->tabQuery(
            $clinic,
            $now,
            $tab,
            onlyUnsent: (bool) ($params['only_unsent'] ?? true),
            window: $params['window'] ?? 'all',
            hours: (int) ($params['hours'] ?? self::DEFAULT_REMINDER_HOURS),
        );

        return $this->respond($query, $clinic, $now, $params, $tab);
    }

    /* =====================================================================
     |  CONSULTA (una sola definición, usada por la lista y por los contadores)
     | ===================================================================== */

    private function tabQuery(
        Clinic $clinic,
        CarbonImmutable $now,
        string $tab,
        bool $onlyUnsent,
        string $window = 'all',
        int $hours = self::DEFAULT_REMINDER_HOURS,
    ): Builder {
        $cfg = self::TABS[$tab];

        $query = Appointment::query()
            ->where('clinic_id', $clinic->id)
            ->where('status', $cfg['status']->value);

        [$from, $to] = match ($cfg['range']) {
            'future' => [$now, $now->addDays(self::HORIZON_DAYS)],
            'past'   => [$now->subDays(self::PAST_DAYS), $now],
            'any'    => [$now->subDays(self::PAST_DAYS), $now->addDays(self::HORIZON_DAYS)],
        };

        $query->where('start_at', '>=', $from)->where('start_at', '<=', $to);

        // Filtro de periodo: solo aplica a las confirmadas (recordatorios).
        if ($tab === 'confirmed') {
            if ($window === 'tomorrow') {
                // "Mañana" según la zona horaria de la clínica.
                $localNow = $now->setTimezone($this->clinicTimezone($clinic));

                $query
                    ->where('start_at', '>=', $localNow->addDay()->startOfDay()->utc())
                    ->where('start_at', '<', $localNow->addDays(2)->startOfDay()->utc());
            } elseif ($window === 'upcoming') {
                $query->where('start_at', '<=', $now->addHours($hours));
            }
        }

        return $onlyUnsent
            ? $query->whereDoesntHave('whatsappLogs', fn ($logs) => $logs->where('category', $cfg['category']))
            : $query;
    }

    /* =====================================================================
     |  RESPUESTA
     | ===================================================================== */

    private function paginationRules(): array
    {
        return [
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    private function respond(
        Builder $query,
        Clinic $clinic,
        CarbonImmutable $now,
        array $params,
        string $tab
    ): JsonResponse {
        $cfg = self::TABS[$tab];
        $category = $cfg['category'];
        $byCategory = fn ($q) => $q->where('category', $category);

        $page = $query
            ->select(['id', 'clinic_id', 'patient_id', 'dentist_user_id', 'title', 'start_at', 'end_at', 'status'])
            ->with(['patient:id,first_name,last_name,phone', 'dentist:id,name'])
            ->withCount(['whatsappLogs as contacts' => $byCategory])
            ->withMax(['whatsappLogs as last_contact_at' => $byCategory], 'opened_at')
            ->orderBy('start_at', $cfg['order'])
            ->paginate((int) ($params['per_page'] ?? 20));

        $countryCode = (string) ($clinic->phone_country_code ?? '52');
        $timezone = $this->clinicTimezone($clinic);

        $rows = $page->getCollection()->map(function (Appointment $a) use ($now, $countryCode, $category) {
            $minutes = (int) $now->diffInMinutes($a->start_at, false); // negativo = ya pasó

            return [
                'appointment_id'  => $a->id,
                'status'          => $a->status instanceof AppointmentStatus ? $a->status->value : $a->status,
                'category'        => $category,
                'start_at'        => $a->start_at->toIso8601String(),
                'end_at'          => $a->end_at->toIso8601String(),
                'minutes_until'   => $minutes,
                'is_urgent'       => $minutes >= 0 && $minutes <= self::URGENT_MINUTES,
                'patient'         => [
                    'id'           => $a->patient_id,
                    'name'         => $a->patient
                        ? trim($a->patient->first_name . ' ' . $a->patient->last_name)
                        : null,
                    'phone'        => $a->patient?->phone,
                    'has_whatsapp' => $this->whatsapp->normalizePhone($a->patient?->phone, $countryCode) !== null,
                ],
                'dentist'         => $a->dentist ? ['id' => $a->dentist->id, 'name' => $a->dentist->name] : null,
                'contacts'        => (int) $a->contacts,
                'last_contact_at' => $a->last_contact_at
                    ? Carbon::parse($a->last_contact_at)->toIso8601String()
                    : null,
            ];
        });

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'per_page'     => $page->perPage(),
                'total'        => $page->total(),
                'timezone'     => $timezone,
            ],
        ]);
    }
}
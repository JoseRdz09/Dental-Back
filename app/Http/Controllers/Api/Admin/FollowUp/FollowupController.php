<?php

namespace App\Http\Controllers\Api\Admin\FollowUp;

use App\Http\Controllers\Api\Admin\FollowUp\Requests\StoreFollowupRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonImmutable;

class FollowupController extends Controller
{
    /**
     * El clinic_id SIEMPRE sale del usuario autenticado, nunca del cliente.
     */
    private function clinicId(Request $request): int
    {
        // Se consulta una sola vez por request
        $clinicId = $request->attributes->get('clinic_id') ?? DB::table('clinic_user')
            ->where('user_id', $request->user()->id)
            ->value('clinic_id');

        abort_if(! $clinicId, 403, 'El usuario no pertenece a ninguna clínica.');
        $request->attributes->set('clinic_id', (int) $clinicId);

        return (int) $clinicId;
    }

    // Cuántos pacientes están pendientes de contactar
    public function summary(Request $request): JsonResponse
    {
        $threshold = $this->overdueThresholdUtc();

        $row = DB::table('v_patients_to_follow_up')
            ->where('clinic_id', $this->clinicId($request))
            ->selectRaw('
                COUNT(*) AS total,
                COUNT(*) FILTER (WHERE last_contact_at IS NULL) AS never,
                COUNT(*) FILTER (WHERE last_contact_at < ?)     AS overdue,
                COUNT(*) FILTER (WHERE last_contact_at >= ?)    AS recent
            ', [$threshold, $threshold])
            ->first();

        return response()->json([
            'total'   => (int) $row->total,
            'never'   => (int) $row->never,
            'overdue' => (int) $row->overdue,
            'recent'  => (int) $row->recent,
        ]);
    }

   // Lista paginada de pacientes que no han regresado
   
    public function pending(Request $request): JsonResponse
    {
        $clinicId = $this->clinicId($request);

        $search = trim((string) $request->query('search', ''));
        $limit = min(max((int) $request->query('limit', 20), 1), 100);
        $page = max((int) $request->query('page', 1), 1);

        // Filtro por fecha del último contacto
        $contactPeriod = $request->query('contact_period');
        $followupStatus = $request->query('followup_status');

        if ($followupStatus !== null && !in_array($followupStatus, ['never', 'recent', 'overdue'], true)) {
            return response()->json(['message' => 'El estatus de seguimiento no es válido.'], 422);
        }

        $allowedPeriods = [
            'today',
            'last_7_days',
            'last_30_days',
            'older_30_days',
            'never',
        ];

        if (
            $contactPeriod !== null &&
            !in_array($contactPeriod, $allowedPeriods, true)
        ) {
            return response()->json([
                'message' => 'El filtro de contacto no es válido.',
            ], 422);
        }

        $query = DB::table('v_patients_to_follow_up')
            ->where('clinic_id', $clinicId);

        /*
        * Zona horaria de la clínica.
        * Los límites se calculan en hora local y después
        * se convierten a UTC para consultar PostgreSQL.
        */
        $timezone = 'America/Mexico_City';

        $today = CarbonImmutable::now($timezone)->startOfDay();

        $tomorrow = $today->addDay();
        $sevenDaysAgo = $today->subDays(7);
        $thirtyDaysAgo = $today->subDays(30);

        // Conversión de límites a UTC
        $todayUtc = $today->utc();
        $tomorrowUtc = $tomorrow->utc();
        $sevenDaysAgoUtc = $sevenDaysAgo->utc();
        $thirtyDaysAgoUtc = $thirtyDaysAgo->utc();

        switch ($contactPeriod) {

            // Contactos realizados durante el día actual
            case 'today':
                $query
                    ->where('last_contact_at', '>=', $todayUtc)
                    ->where('last_contact_at', '<', $tomorrowUtc);
                break;

            // Contactos de los últimos 7 días, sin incluir hoy
            case 'last_7_days':
                $query
                    ->where('last_contact_at', '>=', $sevenDaysAgoUtc)
                    ->where('last_contact_at', '<', $todayUtc);
                break;

            // Contactos de hace 8 a 30 días
            case 'last_30_days':
                $query
                    ->where('last_contact_at', '>=', $thirtyDaysAgoUtc)
                    ->where('last_contact_at', '<', $sevenDaysAgoUtc);
                break;

            // Contactos anteriores a los últimos 30 días
            case 'older_30_days':
                $query->where('last_contact_at', '<', $thirtyDaysAgoUtc);
                break;

            // Pacientes que nunca han recibido seguimiento
            case 'never':
                $query->whereNull('last_contact_at');
                break;
        }

        $overdueThreshold = $this->overdueThresholdUtc();

        match ($followupStatus) {
            'never'   => $query->whereNull('last_contact_at'),
            'recent'  => $query->where('last_contact_at', '>=', $overdueThreshold),
            'overdue' => $query->where('last_contact_at', '<', $overdueThreshold),
            default   => null,
        };

        // Búsqueda por nombre o teléfono
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';

            $query->where(function ($w) use ($like) {
                $w->whereRaw(
                    "(COALESCE(first_name, '') || ' ' || COALESCE(last_name, '')) ILIKE ?",
                    [$like]
                )->orWhere('phone', 'ILIKE', $like);
            });
        }

        // Total después de aplicar los filtros
        $total = (clone $query)->count();

        // Pacientes de la página actual
        $items = $query
        ->select('*')
        ->selectRaw("
            CASE
                WHEN last_contact_at IS NULL THEN 'never'
                WHEN last_contact_at < ?     THEN 'overdue'
                ELSE 'recent'
            END AS followup_status
        ", [$overdueThreshold])
        ->orderBy('last_attended_at')
        ->orderBy('patient_id')
        ->forPage($page, $limit)
        ->get();

        // Obtener último tratamiento de cada paciente
        if ($items->isNotEmpty()) {
            $treatments = DB::table('appointments as a')
                ->join('appointment_items as ai', 'ai.appointment_id', '=', 'a.id')
                ->where('a.clinic_id', $clinicId)
                ->whereIn('a.patient_id', $items->pluck('patient_id'))
                ->where('a.status', 'Completada')
                ->orderBy('a.patient_id')
                ->orderByDesc('a.start_at')
                ->orderBy('ai.id')
                ->selectRaw(
                    'DISTINCT ON (a.patient_id) a.patient_id, ai.description'
                )
                ->pluck('description', 'patient_id');

            $items->transform(function ($row) use ($treatments) {
                $row->last_treatment = $treatments[$row->patient_id] ?? null;

                return $row;
            });
        }

        return response()->json([
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ]);
    }


    // Última atención + historial de contactos de un paciente
   public function history(Request $request, int $patientId): JsonResponse
    {
        $clinicId = $this->clinicId($request);

        $patient = DB::table('patients')
            ->where('clinic_id', $clinicId)
            ->where('id', $patientId)
            ->whereNull('deleted_at')
            ->first(['id', 'first_name', 'last_name', 'phone', 'do_not_contact']);

        if (! $patient) {
            return response()->json(['message' => 'Paciente no encontrado'], 404);
        }

        // Directo de appointments: funciona aunque el paciente no esté en la vista
        $lastAttendedAt = DB::table('appointments')
            ->where('clinic_id', $clinicId)
            ->where('patient_id', $patientId)
            ->where('status', 'Completada')
            ->max('start_at');

        $contacts = DB::table('patient_followups')
            ->where('clinic_id', $clinicId)
            ->where('patient_id', $patientId)
            ->orderByDesc('contacted_at')
            ->limit(50)
            ->get(['id', 'channel', 'outcome', 'contacted_at', 'next_followup_at', 'notes', 'contacted_by']);

        return response()->json([
            'patient' => $patient,
            'last_attended_at' => $lastAttendedAt,
            'contacts' => $contacts,
        ]);
    }

    // Registrar en qué quedó el contacto
    public function store(StoreFollowupRequest $request): JsonResponse
    {
        $data = $request->validated();
        $clinicId = $this->clinicId($request);

        $patientExists = DB::table('patients')
            ->where('clinic_id', $clinicId)
            ->where('id', $data['patient_id'])
            ->whereNull('deleted_at')
            ->exists();

        if (! $patientExists) {
            return response()->json(['message' => 'Paciente no encontrado'], 404);
        }

        $doNotContact = ! empty($data['do_not_contact']);

        // Cuándo volver a escribirle: fecha exacta, o "en X días", o nunca
        $nextFollowupAt = null;
        if (! $doNotContact) {
            if (! empty($data['remind_in_days'])) {
                $nextFollowupAt = now()->addDays((int) $data['remind_in_days'])->toDateString();
            } else {
                $nextFollowupAt = $data['next_followup_at'] ?? null;
            }
        }

        $followup = DB::transaction(function () use ($data, $clinicId, $request, $doNotContact, $nextFollowupAt) {
            $id = DB::table('patient_followups')->insertGetId([
                'clinic_id' => $clinicId,
                'patient_id' => $data['patient_id'],
                'channel' => $data['channel'],
                'outcome' => $data['outcome'],
                'contacted_by' => $request->user()->id,
                'next_followup_at' => $nextFollowupAt,
                'notes' => $data['notes'] ?? null,
            ]);

            if ($doNotContact) {
                DB::table('patients')
                    ->where('clinic_id', $clinicId)
                    ->where('id', $data['patient_id'])
                    ->update(['do_not_contact' => true, 'updated_at' => now()]);
            }

            return DB::table('patient_followups')->where('id', $id)->first();
        });

        return response()->json($followup, 201);
    }

    
    // Listado del último contacto realizado por paciente
    public function contacted(Request $request): JsonResponse
    {
        $clinicId = $this->clinicId($request);

        $search = trim((string) $request->query('search', ''));
        $limit = min(max((int) $request->query('limit', 20), 1), 100);

        // Obtener el último contacto de cada paciente
        $latest = DB::table('patient_followups as f')
            ->where('f.clinic_id', $clinicId)
            ->select([
                'f.id',
                'f.clinic_id',
                'f.patient_id',
                'f.channel',
                'f.outcome',
                'f.contacted_at',
                'f.next_followup_at',
                'f.notes',
                'f.contacted_by',
            ])
            ->selectRaw('
                ROW_NUMBER() OVER (
                    PARTITION BY f.clinic_id, f.patient_id
                    ORDER BY f.contacted_at DESC, f.id DESC
                ) AS row_num
            ');

        $query = DB::query()
            ->fromSub($latest, 'f')
            ->join('patients as p', function ($join) use ($clinicId) {
                $join->on('p.id', '=', 'f.patient_id')
                    ->where('p.clinic_id', '=', $clinicId);
            })
            ->where('f.row_num', 1)
            ->whereNull('p.deleted_at')
            ->select([
                'f.id',
                'f.patient_id',
                'p.first_name',
                'p.last_name',
                'p.phone',
                'f.channel',
                'f.outcome',
                'f.contacted_at',
                'f.next_followup_at',
                'f.notes',
                'f.contacted_by',
            ])
            ->selectRaw("
                CASE
                    WHEN f.contacted_at < ? THEN 'overdue'
                    ELSE 'recent'
                END AS status
            ", [$this->overdueThresholdUtc()]);

        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';

            $query->where(function ($q) use ($like) {
                $q->whereRaw(
                    "CONCAT(p.first_name, ' ', p.last_name) ILIKE ?",
                    [$like]
                )->orWhere('p.phone', 'ILIKE', $like);
            });
        }

        return response()->json(
            $query->orderByDesc('f.contacted_at')
                ->paginate($limit)
        );
    }

    private const CLINIC_TZ = 'America/Mexico_City';

    /**
     * Todo contacto anterior a este instante (UTC) se considera "seguimiento vencido".
     * Se usa en summary, pending y contacted para que siempre coincidan.
     */
    private function overdueThresholdUtc(): CarbonImmutable
    {
        return CarbonImmutable::now(self::CLINIC_TZ)
            ->startOfDay()
            ->subDays(7)
            ->utc();
    }

}
<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Http\Controllers\Api\Admin\Appointment\Enums\AppointmentStatus;
use Carbon\CarbonImmutable;

use Illuminate\Support\Facades\DB;

class FollowUpSeeder extends Seeder
{
    private const CLINIC_ID = 2;

    private const TIMEZONE = 'America/Mexico_City';

    private const MARKER = '[SEED:FOLLOWUP_DEMO_V1]';

    private const PER_SEGMENT = 9;

    public function run(): void
    {
        $now = CarbonImmutable::now(self::TIMEZONE);

        DB::transaction(function () use ($now) {

            /*
            |--------------------------------------------------------------------------
            | 1. Limpiar registros anteriores de este Seeder
            |--------------------------------------------------------------------------
            */

            $oldIds = DB::table('appointments')
                ->where('clinic_id', self::CLINIC_ID)
                ->where('notes', 'like', '%' . self::MARKER . '%')
                ->pluck('id')
                ->all();

            if ($oldIds) {
                DB::table('payments')
                    ->whereIn('appointment_id', $oldIds)
                    ->delete();

                DB::table('appointment_items')
                    ->whereIn('appointment_id', $oldIds)
                    ->delete();

                DB::table('appointments')
                    ->whereIn('id', $oldIds)
                    ->delete();
            }

            /*
            |--------------------------------------------------------------------------
            | 2. Obtener pacientes sin ninguna cita registrada
            |--------------------------------------------------------------------------
            */

            $patients = DB::table('patients')
                ->where('patients.clinic_id', self::CLINIC_ID)
                ->whereNull('patients.deleted_at')
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('appointments')
                        ->whereColumn(
                            'appointments.patient_id',
                            'patients.id'
                        )
                        ->whereColumn(
                            'appointments.clinic_id',
                            'patients.clinic_id'
                        );
                })
                ->pluck('patients.id')
                ->shuffle()
                ->values();

            $required = self::PER_SEGMENT * 3;

            if ($patients->count() < $required) {
                throw new RuntimeException(
                    "Se necesitan {$required} pacientes sin citas previas. " .
                    "Solo se encontraron {$patients->count()}."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | 3. Obtener tratamientos activos
            |--------------------------------------------------------------------------
            */

            $treatments = DB::table('treatments')
                ->where('clinic_id', self::CLINIC_ID)
                ->where('is_active', true)
                ->select('id', 'name', 'duration', 'price')
                ->get();

            if ($treatments->isEmpty()) {
                throw new RuntimeException(
                    'No hay tratamientos activos disponibles.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | 4. Obtener dentistas activos
            |--------------------------------------------------------------------------
            */

            $dentists = DB::table('clinic_user')
                ->join(
                    'users',
                    'users.id',
                    '=',
                    'clinic_user.user_id'
                )
                ->where('clinic_user.clinic_id', self::CLINIC_ID)
                ->where('clinic_user.role', 'dentist')
                ->where('users.is_active', true)
                ->whereNull('users.deleted_at')
                ->pluck('clinic_user.user_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if (empty($dentists)) {
                throw new RuntimeException(
                    'No hay dentistas activos disponibles.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | 5. Definir segmentos de seguimiento
            |--------------------------------------------------------------------------
            */

            $segments = [
                'recordatorio' => [
                    'months' => 2,
                ],

                'seguimiento' => [
                    'months' => 4,
                ],

                'reactivar' => [
                    'months' => 8,
                ],
            ];

            $created = [];

            $patientIndex = 0;

            /*
            |--------------------------------------------------------------------------
            | 6. Generar una cita por paciente
            |--------------------------------------------------------------------------
            */

            foreach ($segments as $segment => $config) {

                for ($i = 0; $i < self::PER_SEGMENT; $i++) {

                    $patientId = (int) $patients[$patientIndex++];

                    $treatment = $treatments->random();

                    $dentistId = $dentists[
                        array_rand($dentists)
                    ];

                    /*
                    |--------------------------------------------------------------------------
                    | Fecha pasada
                    |--------------------------------------------------------------------------
                    */

                    $startAt = $now
                        ->subMonths($config['months'])
                        ->subDays(random_int(0, 15))
                        ->setTime(
                            random_int(9, 16),
                            [0, 30][random_int(0, 1)]
                        );

                    $duration = max(
                        30,
                        (int) $treatment->duration
                    );

                    $endAt = $startAt->addMinutes($duration);

                    $createdAt = $startAt->subDays(
                        random_int(1, 15)
                    );

                    $price = (float) $treatment->price;

                    /*
                    |--------------------------------------------------------------------------
                    | Insertar cita
                    |--------------------------------------------------------------------------
                    */

                    $appointmentId = DB::table('appointments')
                        ->insertGetId([
                            'clinic_id' => self::CLINIC_ID,
                            'patient_id' => $patientId,
                            'dentist_user_id' => $dentistId,
                            'title' => $treatment->name,
                            'start_at' => $startAt->utc()
                                ->format('Y-m-d H:i:sP'),
                            'end_at' => $endAt->utc()
                                ->format('Y-m-d H:i:sP'),
                            'status' => AppointmentStatus::Completed->value,
                            'notes' => self::MARKER .
                                " Paciente demo de seguimiento: {$segment}",
                            'created_at' => $createdAt->utc()
                                ->format('Y-m-d H:i:s'),
                            'updated_at' => $createdAt->utc()
                                ->format('Y-m-d H:i:s'),
                        ]);

                    /*
                    |--------------------------------------------------------------------------
                    | Insertar tratamiento de la cita
                    |--------------------------------------------------------------------------
                    */

                    DB::table('appointment_items')->insert([
                        'appointment_id' => $appointmentId,
                        'type' => 'treatment',
                        'treatment_id' => $treatment->id,
                        'product_id' => null,
                        'description' => $treatment->name,
                        'quantity' => 1,
                        'unit_price' => $price,
                        'total' => $price,
                        'created_at' => $createdAt->utc()
                            ->format('Y-m-d H:i:s'),
                        'updated_at' => $createdAt->utc()
                            ->format('Y-m-d H:i:s'),
                    ]);

                    $created[$segment][] = [
                        'patient_id' => $patientId,
                        'appointment_id' => $appointmentId,
                        'date' => $startAt->format('d/m/Y'),
                    ];
                }
            }

            /*
            |--------------------------------------------------------------------------
            | 7. Mostrar resultados
            |--------------------------------------------------------------------------
            */

            $this->command?->newLine();

            $this->command?->info(
                'Pacientes de demostración para seguimiento generados.'
            );

            $this->command?->table(
                ['Segmento', 'Pacientes'],
                [
                    ['Recordatorio (1-3 meses)', count($created['recordatorio'])],
                    ['Seguimiento (3-6 meses)', count($created['seguimiento'])],
                    ['Reactivar (más de 6 meses)', count($created['reactivar'])],
                    ['TOTAL', $patientIndex],
                ]
            );

            $this->command?->info(
                'Cada paciente tiene una sola cita completada y pasada.'
            );
        });
    }
}
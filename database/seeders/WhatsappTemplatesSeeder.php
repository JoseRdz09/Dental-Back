<?php
declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class WhatsappTemplatesSeeder extends Seeder
{
    private const CLINIC_ID = 2;

    public function run(): void
    {
        if (!DB::table('clinics')->where('id', self::CLINIC_ID)->exists()) {
            throw new RuntimeException('La clínica ID 2 no existe.');
        }

        $templates = [
            [
                'name' => 'Solicitar confirmación de cita',
                'category' => 'confirmation',
                'classification' => 'pending',
                'body' => <<<'TEXT'
Hola {{patient_name}}, te saludamos de {{clinic_name}}.

Te recordamos que tienes una cita dental programada:

Fecha: {{appointment_date}}
Hora: {{appointment_time}}

¿Podrías confirmarnos si asistirás?

¡Gracias por confiar en nosotros!
TEXT
            ],
            [
                'name' => 'Confirmación recibida',
                'category' => 'confirmation',
                'classification' => 'confirmed',
                'body' => <<<'TEXT'
Hola {{patient_name}}.

¡Gracias por confirmar tu cita con {{clinic_name}}!

Te esperamos el día {{appointment_date}} a las {{appointment_time}}.

Será un gusto atenderte.
TEXT
            ],
            [
                'name' => 'Recordatorio de cita pendiente',
                'category' => 'reminder',
                'classification' => 'pending',
                'body' => <<<'TEXT'
Hola {{patient_name}}.

Te recordamos que tienes una cita programada en {{clinic_name}}.

Fecha: {{appointment_date}}
Hora: {{appointment_time}}

Tu asistencia todavía está pendiente de confirmación.

¿Podrías indicarnos si asistirás?
TEXT
            ],
            [
                'name' => 'Recordatorio de cita confirmada',
                'category' => 'reminder',
                'classification' => 'confirmed',
                'body' => <<<'TEXT'
Hola {{patient_name}}.

¡Te esperamos mañana en {{clinic_name}}!

Fecha: {{appointment_date}}
Hora: {{appointment_time}}

Tu cita se encuentra confirmada.

Si necesitas realizar algún cambio, comunícate con nosotros.
TEXT
            ],
            [
                'name' => 'Primer aviso de confirmación',
                'category' => 'unconfirmed',
                'classification' => 'pending',
                'body' => <<<'TEXT'
Hola {{patient_name}}.

En {{clinic_name}} queremos confirmar tu asistencia a la cita programada:

Fecha: {{appointment_date}}
Hora: {{appointment_time}}

Aún no hemos recibido tu confirmación.

¿Podrías indicarnos si podrás asistir?
TEXT
            ],
            [
                'name' => 'Segundo aviso de confirmación',
                'category' => 'unconfirmed',
                'classification' => 'pending_followup',
                'body' => <<<'TEXT'
Hola {{patient_name}}.

Te contactamos nuevamente de {{clinic_name}} porque todavía no hemos recibido confirmación de tu cita del {{appointment_date}} a las {{appointment_time}}.

Nos gustaría saber si deseas conservar tu espacio.

¡Esperamos tu respuesta!
TEXT
            ],
            [
                'name' => 'Seguimiento después de consulta',
                'category' => 'followup',
                'classification' => 'completed',
                'body' => <<<'TEXT'
Hola {{patient_name}}.

Esperamos que te encuentres muy bien después de tu visita a {{clinic_name}}.

Queremos saber cómo te has sentido después de tu atención dental.

Si tienes alguna molestia o duda, estamos para ayudarte.
TEXT
            ],
            [
                'name' => 'Seguimiento de tratamiento pendiente',
                'category' => 'followup',
                'classification' => 'pending_treatment',
                'body' => <<<'TEXT'
Hola {{patient_name}}.

En {{clinic_name}} queremos dar seguimiento a tu tratamiento dental.

Nos gustaría ayudarte a continuar con tu atención para cuidar tu salud bucal.

¿Te gustaría programar una nueva cita?
TEXT
            ],
            [
                'name' => 'Seguimiento de paciente ausente',
                'category' => 'followup',
                'classification' => 'no_show',
                'body' => <<<'TEXT'
Hola {{patient_name}}.

Notamos que no pudiste asistir a tu cita en {{clinic_name}}.

Esperamos que todo se encuentre bien.

Si lo deseas, podemos ayudarte a programar una nueva fecha.

¿Te gustaría reagendar?
TEXT
            ],
            [
                'name' => 'Seguimiento de cita cancelada',
                'category' => 'followup',
                'classification' => 'cancelled',
                'body' => <<<'TEXT'
Hola {{patient_name}}.

Sabemos que tu cita en {{clinic_name}} fue cancelada.

Si deseas continuar con tu atención dental, podemos ayudarte a encontrar una nueva fecha.

¡Estamos a tus órdenes!
TEXT
            ],
            [
                'name' => 'Invitación a reagendar',
                'category' => 'followup',
                'classification' => 'reschedule',
                'body' => <<<'TEXT'
Hola {{patient_name}}.

En {{clinic_name}} nos gustaría ayudarte a programar tu próxima visita.

Queremos que puedas continuar con tu atención dental.

¿Te gustaría que agendáramos una nueva cita?
TEXT
            ],
            [
                'name' => 'Seguimiento sin respuesta',
                'category' => 'followup',
                'classification' => 'no_response',
                'body' => <<<'TEXT'
Hola {{patient_name}}.

Te contactamos nuevamente de {{clinic_name}} para saber si todavía estás interesado en continuar con tu atención dental.

Si deseas agendar una cita o tienes alguna duda, estaremos encantados de ayudarte.

¡Gracias por tu tiempo!
TEXT
            ],
        ];

        DB::transaction(function () use ($templates): void {
            $now = now();

            foreach ($templates as $template) {
                $exists = DB::table('whatsapp_templates')
                    ->where('clinic_id', self::CLINIC_ID)
                    ->where('name', $template['name'])
                    ->exists();

                if ($exists) {
                    continue;
                }

                DB::table('whatsapp_templates')->insert([
                    'clinic_id' => self::CLINIC_ID,
                    'name' => $template['name'],
                    'category' => $template['category'],
                    'classification' => $template['classification'],
                    'body' => $template['body'],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }
}
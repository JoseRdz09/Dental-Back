<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->boolean('do_not_contact')->default(false);
        });

        /*
         * IMPORTANTE: agrega estas dos condiciones al WHERE de tu vista
         * v_patients_to_follow_up (CREATE OR REPLACE VIEW):
         *
         *   AND p.do_not_contact = false
         *   AND NOT EXISTS (
         *     SELECT 1 FROM patient_followups f2
         *     WHERE f2.clinic_id = p.clinic_id
         *       AND f2.patient_id = p.id
         *       AND f2.next_followup_at > now()
         *   )
         *
         * Así, "volver a intentar el 15" oculta al paciente hasta esa fecha
         * y "No volver a contactar" lo excluye definitivamente.
         */
    }

    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dropColumn('do_not_contact');
        });
    }
};
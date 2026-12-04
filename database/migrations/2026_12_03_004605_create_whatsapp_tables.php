<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('whatsapp_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('category', 30);              // follow_up, reminder, confirmation, reactivation, payment, custom
            $t->string('classification', 30)->nullable(); // null = aplica a todos los pacientes
            $t->text('body');                        // "Hola {{patient_name}}, te esperamos el {{date}} a las {{time}}..."
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->index(['clinic_id', 'category', 'is_active']);
        });

        Schema::create('whatsapp_message_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $t->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $t->foreignId('appointment_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('template_id')->nullable()->constrained('whatsapp_templates')->nullOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->string('phone', 20);
            $t->text('message');
            $t->timestamp('opened_at');
            $t->index(['patient_id', 'opened_at']);
        });

        Schema::table('whatsapp_message_logs', function (Blueprint $t) {
            $t->string('category', 30)->nullable()->after('template_id');
            $t->index(['appointment_id', 'category']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_message_logs');
        Schema::dropIfExists('whatsapp_templates');
    }
};

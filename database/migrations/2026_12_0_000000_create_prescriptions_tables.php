<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('prescriptions', function (Blueprint $t) {
            $t->id();
            $t->string('folio', 20)->nullable()->unique();
            $t->foreignId('clinic_id')->constrained();
            $t->foreignId('patient_id')->constrained();
            $t->foreignId('created_by')->constrained('users');
            $t->string('doctor_name', 150);
            $t->string('doctor_license', 30);
            $t->string('doctor_institution', 150);
            $t->string('diagnosis', 500);
            $t->string('allergies', 300)->nullable();
            $t->decimal('weight', 5, 2)->nullable();
            $t->text('instructions')->nullable();
            $t->timestamp('issued_at');
            $t->timestamps();
        });

        Schema::create('prescription_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('prescription_id')->constrained()->cascadeOnDelete();
            $t->string('medication', 150);
            $t->string('presentation', 100);
            $t->string('dose', 100);
            $t->string('route', 50);
            $t->string('frequency', 100);
            $t->string('duration', 100);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prescription_items');
        Schema::dropIfExists('prescriptions');
    }
};

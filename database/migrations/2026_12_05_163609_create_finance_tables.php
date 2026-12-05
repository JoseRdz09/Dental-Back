<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('color', 7)->default('#64748b');
            $t->string('type', 10)->default('variable'); // fixed | variable
            $t->boolean('is_active')->default(true);
            $t->timestamps();

            $t->unique(['organization_id', 'name']);
        });

        Schema::create('expenses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->cascadeOnDelete();
            // NULL = gasto general de la organización (no de una clínica)
            $t->foreignId('clinic_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('expense_category_id')->constrained('expense_categories')->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $t->string('supplier', 120)->nullable();
            $t->string('description', 255);
            $t->decimal('amount', 12, 2);

            $t->date('expense_date');          // fecha del gasto / factura
            $t->date('due_date')->nullable();  // vencimiento (si queda por pagar)
            $t->date('paid_on')->nullable();   // fecha real de pago (base de "cuánto gasté")
            $t->string('status', 12)->default('paid'); // pending | paid | cancelled

            $t->string('payment_method', 20)->nullable(); // cash, transfer, card...
            $t->string('reference', 60)->nullable();
            $t->text('notes')->nullable();

            $t->timestamps();
            $t->softDeletes();

            $t->index(['organization_id', 'status', 'paid_on']);
            $t->index(['clinic_id', 'status', 'paid_on']);
            $t->index(['expense_category_id']);
            $t->index(['status', 'due_date']);
        });

        DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_amount_positive CHECK (amount > 0)');
        DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_status_valid CHECK (status IN ('pending','paid','cancelled'))");
        DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_paid_requires_date CHECK (status <> 'paid' OR paid_on IS NOT NULL)");
        DB::statement("ALTER TABLE expense_categories ADD CONSTRAINT expense_categories_type_valid CHECK (type IN ('fixed','variable'))");

        // Para "cuánto me deben" y reportes de ingresos (si aún no existen)
        DB::statement('CREATE INDEX IF NOT EXISTS payments_clinic_status_paid_at_idx ON payments (clinic_id, status, paid_at)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS payments_clinic_status_paid_at_idx');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }
};
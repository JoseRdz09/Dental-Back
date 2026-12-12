<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use App\Http\Controllers\Api\Auth\AuthController;
use App\Http\Controllers\Api\Admin\Appointment\AppointmentController;
use App\Http\Controllers\Api\Owner\ClinicTeam\ClinicTeamController;
use App\Http\Controllers\Api\Owner\Clinic\ClinicController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\Admin\Patient\PatientController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\Owner\Treatment\TreatmentController;
use App\Http\Controllers\Api\Admin\Payment\PaymentController;
use App\Http\Controllers\Api\Owner\DashboardOwner\DashboardOwnerController;
use App\Http\Controllers\Api\Admin\FollowUp\FollowupController;
use App\Http\Controllers\Api\Admin\Notification\NotificationController;
use App\Http\Controllers\Api\Admin\WhatsApp\WhatsAppController;
use App\Http\Controllers\Api\Owner\Finance\ExpenseCategoryController;
use App\Http\Controllers\Api\Owner\Finance\ExpenseController;
use App\Http\Controllers\Api\Owner\Finance\FinanceOwnerController;
use App\Http\Controllers\Api\Admin\Patient\RecordMedical\PatientRecordController;
use App\Http\Controllers\Api\Admin\Prescription\PrescriptionController;


// Autenticación
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');

Route::middleware('auth:sanctum')->group(function () {

    // Sesión
    Route::get('/user', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Citas
    Route::get('/appointments/clinics', [AppointmentController::class, 'clinics']);
    Route::get('/appointments', [AppointmentController::class, 'index']);
    Route::get('/appointments/stats', [AppointmentController::class, 'stats']);
    Route::get('/appointments/options', [AppointmentController::class, 'options']);
    Route::get('/clinics/{clinicId}/patients/search', [AppointmentController::class, 'searchPatients']);

    // Crear cita con uno o varios conceptos
    Route::post('/appointments', [AppointmentController::class, 'store']);

    // Actualizar información general de la cita
    Route::put('/appointments/{appointment}', [AppointmentController::class, 'update']);

    // Get individual
    Route::get('/appointments/{appointment}', [AppointmentController::class, 'show']);

    // Agregar conceptos a una cita existente
    Route::post('/appointments/{appointment}/items', [AppointmentController::class, 'addItems']);

    // Eliminar un concepto de una cita
    Route::delete('/appointments/{appointment}/items/{itemId}', [AppointmentController::class, 'destroyItem']);

    // Clínicas
    Route::post('/clinics', [ClinicController::class, 'store']);
    Route::get('/my-clinics', [ClinicController::class, 'myClinics']);
    Route::put('/my-clinics/{clinic}', [ClinicController::class, 'update']);
    Route::delete('/clinics/{clinicId}', [ClinicController::class, 'destroy']);

    // Equipo clínico
    Route::get('/clinics/team', [ClinicTeamController::class, 'index']);
    Route::put('/clinics/{clinicId}/team/{userId}', [ClinicTeamController::class, 'update'])
        ->whereNumber('clinicId')
        ->whereNumber('userId');
    Route::delete('/users/{userId}', [ClinicTeamController::class, 'destroy']);
    Route::get('/patients/directory', [PatientController::class, 'directory']);

    // Vincular contraseña a una cuenta nueva del equipo clínico
    Route::post('/clinics/{clinicId}/team', [ClinicTeamController::class, 'store'])
        ->whereNumber('clinicId');

    // Profile Settings
    Route::get('/settings', [SettingsController::class, 'show']);
    Route::put('/settings/profile', [SettingsController::class, 'updateProfile']);
    Route::put('/settings/password', [SettingsController::class, 'updatePassword']);

    // Organización Settings
    Route::get('/organizations/{organization}', [OrganizationController::class, 'show']);
    Route::put('/organizations/{organization}', [OrganizationController::class, 'update']);

    // Patients
    Route::apiResource('patients', PatientController::class);
    Route::get('patients/{patient}/record', [PatientRecordController::class, 'show']);

    // Treatments
    Route::prefix('clinics/{clinicId}/treatments')
        ->whereNumber('clinicId')
        ->group(function () {
            Route::get('/', [TreatmentController::class, 'index']);
            Route::post('/', [TreatmentController::class, 'store']);
            Route::put('/{id}', [TreatmentController::class, 'update']);
            Route::patch('/{id}', [TreatmentController::class, 'update']);
            Route::delete('/{id}', [TreatmentController::class, 'destroy']);
        });

    // Estado de cuenta y pagos generales
    Route::prefix('clinics/{clinicId}/patients/{patientId}')
        ->whereNumber('clinicId')
        ->whereNumber('patientId')
        ->group(function () {
            Route::get('/account', [PaymentController::class, 'account']);
            Route::post('/payments', [PaymentController::class, 'store']);
            Route::post('/payments/{payment}/cancel', [PaymentController::class, 'cancel'])
                ->whereNumber('payment');
        });

    // Payment
    Route::get('/clinics/{clinicId}/receivables', [PaymentController::class, 'receivables']);

    // Dashboard Owner
    Route::prefix('dashboard-owner')->group(function () {
        Route::get('/clinics', [DashboardOwnerController::class, 'clinics']);
        Route::get('/stats', [DashboardOwnerController::class, 'stats']);
        Route::get('/team', [DashboardOwnerController::class, 'team']);
    });

    // Seguimientos
    Route::prefix('followups')->group(function () {
        Route::get('/summary', [FollowupController::class, 'summary']);

        // Pacientes que necesitan contacto
        Route::get('/pending', [FollowupController::class, 'pending']);

        // Contactos realizados
        Route::get('/contacted', [FollowupController::class, 'contacted']);

        // Próximos contactos
        Route::get('/upcoming', [FollowupController::class, 'upcoming']);

        // Historial individual
        Route::get('/patients/{patientId}/history', [FollowupController::class, 'history']);

        // Registrar seguimiento
        Route::post('/', [FollowupController::class, 'store']);
    });

    // WhatsApp: plantillas y generación de link
    Route::prefix('admin/whatsapp')->group(function () {
        Route::get('templates', [WhatsAppController::class, 'templates']);
        Route::post('link', [WhatsAppController::class, 'link'])->middleware('throttle:60,1');
    });

    // WhatsApp: notificaciones por estado de cita
    Route::prefix('admin/notifications')->group(function () {
        Route::get('summary', [NotificationController::class, 'summary']);
        Route::get('{tab}', [NotificationController::class, 'index'])
            ->whereIn('tab', ['pending', 'confirmed', 'completed', 'cancelled']);
    });

    //Gastos y finanzas
    Route::prefix('finance')->group(function () {
        Route::get('summary', [FinanceOwnerController::class, 'summary']);

        Route::get('expenses', [ExpenseController::class, 'index']);
        Route::post('expenses', [ExpenseController::class, 'store']);
        Route::put('expenses/{id}', [ExpenseController::class, 'update']);
        Route::post('expenses/{id}/pay', [ExpenseController::class, 'pay']);
        Route::delete('expenses/{id}', [ExpenseController::class, 'destroy']);

        Route::get('categories', [ExpenseCategoryController::class, 'index']);
        Route::post('categories', [ExpenseCategoryController::class, 'store']);
        Route::put('categories/{id}', [ExpenseCategoryController::class, 'update']);
        Route::delete('categories/{id}', [ExpenseCategoryController::class, 'destroy']);
    });

    //Recetas
    Route::get('patients/{patient}/prescriptions', [PrescriptionController::class, 'index']);
    Route::post('patients/{patient}/prescriptions', [PrescriptionController::class, 'store']);
    Route::put('dentists/{userId}/profile', [\App\Http\Controllers\Api\Admin\Prescription\DentistProfileController::class, 'update']);
    

});
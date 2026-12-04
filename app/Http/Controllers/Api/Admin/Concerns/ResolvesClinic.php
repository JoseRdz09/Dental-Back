<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Concerns;

use App\Models\Clinic;
use Illuminate\Http\Request;

trait ResolvesClinic
{
    /**
     * La clínica SIEMPRE sale del usuario autenticado, nunca del cliente.
     * Se consulta una sola vez por request.
     */
    private function clinic(Request $request): Clinic
    {
        $cached = $request->attributes->get('clinic');

        if ($cached instanceof Clinic) {
            return $cached;
        }

        $clinic = Clinic::query()
            ->whereHas('users', fn ($q) => $q->where('users.id', $request->user()->id))
            ->orderBy('clinics.id') // determinista si pertenece a varias
            ->first();

        abort_if(! $clinic, 403, 'El usuario no pertenece a ninguna clínica.');

        $request->attributes->set('clinic', $clinic);
        $request->attributes->set('clinic_id', (int) $clinic->id); // compatible con tu otro controlador

        return $clinic;
    }

    private function clinicTimezone(Clinic $clinic): string
    {
        return $clinic->timezone ?: config('app.timezone', 'UTC');
    }
}
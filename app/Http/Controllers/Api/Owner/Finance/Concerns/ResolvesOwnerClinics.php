<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Owner\Finance\Concerns;

use App\Models\Clinic;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Lógica de acceso a clínicas y rangos por zona horaria,
 * extraída tal cual de DashboardOwnerController.
 */
trait ResolvesOwnerClinics
{
    private function clinicsQuery(Request $request): Builder
    {
        $userId = (int) $request->user()->id;

        return Clinic::query()
            ->where('clinics.status', 'active')
            ->whereIn('clinics.organization_id', function ($sub) use ($userId) {
                $sub->select('organization_id')
                    ->from('organization_user')
                    ->where('user_id', $userId);
            });
    }

    private function selectedClinics(Request $request, ?int $clinicId): Collection
    {
        $clinics = $this->clinicsQuery($request)
            ->when($clinicId, fn ($q) => $q->whereKey($clinicId))
            ->get(['id', 'timezone', 'organization_id']);

        abort_if($clinics->isEmpty(), 403, 'No tienes acceso a esta clínica.');

        return $clinics;
    }

    /** IDs de organizaciones del usuario. */
    private function organizationIds(Request $request): array
    {
        return $this->clinicsQuery($request)
            ->distinct()->pluck('clinics.organization_id')->map(fn ($i) => (int) $i)->all();
    }

    /** Rango [inicio de mes, inicio del siguiente) por clínica, en su zona horaria. */
    private function buildMonthRanges(Collection $clinics, string $month, int $span = 1): Collection
    {
        $default = config('app.timezone', 'UTC');

        return $clinics->map(function ($clinic) use ($month, $default, $span) {
            $tz = $clinic->timezone ?: $default;
            $start = CarbonImmutable::createFromFormat('!Y-m', $month, $tz)->startOfMonth();

            return [
                'clinic_id' => (int) $clinic->id,
                'timezone' => $tz,
                'start' => $start,
                'end' => $start->addMonths($span),
            ];
        })->values();
    }

    private function toCents(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}
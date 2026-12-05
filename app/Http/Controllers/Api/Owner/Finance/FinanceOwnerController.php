<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Owner\Finance;

use App\Http\Controllers\Api\Owner\Finance\Concerns\ResolvesOwnerClinics;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class FinanceOwnerController extends Controller
{
    use ResolvesOwnerClinics;

    private const TREND_MONTHS = 6;

    /**
     * Responde las 7 preguntas del propietario para un mes.
     * GET /owner/finance/summary?month=2026-12&clinic_id=
     */
    public function summary(Request $request): JsonResponse
    {
        $v = $request->validate([
            'clinic_id' => ['nullable', 'integer', 'min:1'],
            'month' => ['required', 'date_format:Y-m'],
        ]);

        $clinicId = isset($v['clinic_id']) ? (int) $v['clinic_id'] : null;
        $clinics = $this->selectedClinics($request, $clinicId);
        $clinicIds = $clinics->pluck('id')->all();
        $orgIds = $clinics->pluck('organization_id')->unique()->all();

        $monthStart = CarbonImmutable::createFromFormat('!Y-m', $v['month'])->startOfMonth();
        $from = $monthStart->toDateString();
        $to = $monthStart->endOfMonth()->toDateString();

        $scope = fn () => $this->expensesScope($orgIds, $clinicIds, $clinicId !== null);

        // 1) ¿Cuánto ingresó este mes?
        $income = $this->sumPayments($this->buildMonthRanges($clinics, $v['month']));

        // 2) ¿Cuánto gasté? (solo gastos pagados en el mes)
        $spentCents = $this->toCents(
            $scope()->where('expenses.status', Expense::PAID)
                ->whereBetween('expenses.paid_on', [$from, $to])
                ->sum('expenses.amount')
        );
        $spent = $spentCents / 100;

        // 3) ¿Cuánto tengo disponible? (histórico: cobrado - pagado, sin saldo inicial)
        $allIncomeCents = $this->toCents(
            Payment::query()->whereIn('clinic_id', $clinicIds)->where('status', 'completed')->sum('amount')
        );
        $allSpentCents = $this->toCents(
            $scope()->where('expenses.status', Expense::PAID)->sum('expenses.amount')
        );
        $cashBalance = ($allIncomeCents - $allSpentCents) / 100;

        // 4) ¿Cuánto debo pagar?
        $payable = $scope()->toBase()
            ->where('expenses.status', Expense::PENDING)
            ->selectRaw(
                'COALESCE(SUM(expenses.amount),0) AS total,
                 COUNT(*) AS count,
                 COALESCE(SUM(expenses.amount) FILTER (WHERE expenses.due_date < CURRENT_DATE),0) AS overdue,
                 COUNT(*) FILTER (WHERE expenses.due_date < CURRENT_DATE) AS overdue_count'
            )->first();

        // 5) ¿Cuánto me deben los pacientes? (pagos pendientes de cobro)
        $receivable = Payment::query()->toBase()
            ->whereIn('clinic_id', $clinicIds)
            ->where('status', 'pending')
            ->selectRaw('COALESCE(SUM(amount),0) AS total, COUNT(*) AS count')
            ->first();

        // 6) ¿En qué gasto más?
        $byCategory = $scope()
            ->join('expense_categories as c', 'c.id', '=', 'expenses.expense_category_id')
            ->where('expenses.status', Expense::PAID)
            ->whereBetween('expenses.paid_on', [$from, $to])
            ->groupBy('c.id', 'c.name', 'c.color', 'c.type')
            ->orderByDesc('total')
            ->selectRaw('c.id, c.name, c.color, c.type, SUM(expenses.amount) AS total')
            ->get()
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'name' => $r->name,
                'color' => $r->color,
                'type' => $r->type,
                'total' => round((float) $r->total, 2),
                'percent' => $spent > 0 ? round(((float) $r->total / $spent) * 100, 1) : 0,
            ])->values();

        // 7) ¿Cuánto genero realmente? (utilidad neta y margen)
        $net = ($this->toCents($income) - $spentCents) / 100;
        $margin = $income > 0 ? round(($net / $income) * 100, 1) : null;

        return response()->json(['data' => [
            'month' => $v['month'],
            'income' => $income,
            'expenses' => $spent,
            'net' => $net,
            'margin' => $margin,
            'cashBalance' => $cashBalance,
            'payable' => [
                'total' => round((float) $payable->total, 2),
                'count' => (int) $payable->count,
                'overdue' => round((float) $payable->overdue, 2),
                'overdueCount' => (int) $payable->overdue_count,
            ],
            'receivable' => [
                'total' => round((float) $receivable->total, 2),
                'count' => (int) $receivable->count,
            ],
            'byCategory' => $byCategory,
            'trend' => $this->trend($clinics, $orgIds, $clinicIds, $clinicId !== null, $monthStart),
        ]]);
    }

    /* ------------------------------------------------------------------ */

    private function expensesScope(array $orgIds, array $clinicIds, bool $singleClinic): Builder
    {
        return Expense::query()
            ->whereIn('expenses.organization_id', $orgIds)
            ->where(function ($q) use ($clinicIds, $singleClinic) {
                $q->whereIn('expenses.clinic_id', $clinicIds);
                // Vista "todas las clínicas" incluye gastos generales de la organización.
                if (! $singleClinic) {
                    $q->orWhereNull('expenses.clinic_id');
                }
            });
    }

    private function sumPayments(Collection $ranges): float
    {
        $cents = 0;
        foreach ($ranges as $r) {
            $cents += $this->toCents(
                Payment::query()
                    ->where('clinic_id', $r['clinic_id'])
                    ->where('status', 'completed')
                    ->where('paid_at', '>=', $r['start']->utc())
                    ->where('paid_at', '<', $r['end']->utc())
                    ->sum('amount')
            );
        }

        return $cents / 100;
    }

    /** Ingresos vs gastos de los últimos 6 meses (incluye el seleccionado). */
    private function trend(Collection $clinics, array $orgIds, array $clinicIds, bool $single, CarbonImmutable $monthStart): array
    {
        $first = $monthStart->subMonths(self::TREND_MONTHS - 1);
        $months = [];
        for ($i = 0; $i < self::TREND_MONTHS; $i++) {
            $months[$first->addMonths($i)->format('Y-m')] = ['income' => 0, 'expenses' => 0];
        }

        $default = config('app.timezone', 'UTC');
        foreach ($clinics as $clinic) {
            $tz = $clinic->timezone ?: $default;
            $start = CarbonImmutable::createFromFormat('!Y-m', $first->format('Y-m'), $tz)->startOfMonth();
            $end = CarbonImmutable::createFromFormat('!Y-m', $monthStart->format('Y-m'), $tz)->startOfMonth()->addMonth();

            $rows = Payment::query()
                ->where('clinic_id', $clinic->id)
                ->where('status', 'completed')
                ->where('paid_at', '>=', $start->utc())
                ->where('paid_at', '<', $end->utc())
                ->selectRaw("to_char(paid_at AT TIME ZONE ?::text, 'YYYY-MM') AS ym, SUM(amount) AS total", [$tz])
                ->groupBy('ym')
                ->get();

            foreach ($rows as $row) {
                if (isset($months[$row->ym])) {
                    $months[$row->ym]['income'] += $this->toCents($row->total);
                }
            }
        }

        $rows = $this->expensesScope($orgIds, $clinicIds, $single)
            ->where('expenses.status', Expense::PAID)
            ->whereBetween('expenses.paid_on', [$first->toDateString(), $monthStart->endOfMonth()->toDateString()])
            ->selectRaw("to_char(expenses.paid_on, 'YYYY-MM') AS ym, SUM(expenses.amount) AS total")
            ->groupBy('ym')
            ->get();

        foreach ($rows as $row) {
            if (isset($months[$row->ym])) {
                $months[$row->ym]['expenses'] += $this->toCents($row->total);
            }
        }

        return collect($months)->map(fn ($m, $ym) => [
            'month' => $ym,
            'income' => $m['income'] / 100,
            'expenses' => $m['expenses'] / 100,
            'net' => ($m['income'] - $m['expenses']) / 100,
        ])->values()->all();
    }
}
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Owner\Finance;

use App\Http\Controllers\Api\Owner\Finance\Concerns\ResolvesOwnerClinics;
use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ExpenseController extends Controller
{
    use ResolvesOwnerClinics;

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'clinic_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['pending', 'paid', 'cancelled'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $orgIds = $this->organizationIds($request);
        abort_if(empty($orgIds), 403);

        $page = Expense::query()
            ->with(['category:id,name,color', 'clinic:id,name'])
            ->whereIn('organization_id', $orgIds)
            ->when($v['clinic_id'] ?? null, fn ($q, $id) => $q->where('clinic_id', $id))
            ->when($v['category_id'] ?? null, fn ($q, $id) => $q->where('expense_category_id', $id))
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('expense_date', '>=', $d))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('expense_date', '<=', $d))
            ->when($v['search'] ?? null, function ($q, $s) {
                $q->where(fn ($w) => $w->where('description', 'ilike', "%{$s}%")
                    ->orWhere('supplier', 'ilike', "%{$s}%"));
            })
            ->orderByDesc('expense_date')->orderByDesc('id')
            ->paginate($v['per_page'] ?? 20);

        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $data = $this->normalize($request, $data);
        $data['created_by'] = $request->user()->id;

        $expense = Expense::create($data)->load(['category:id,name,color', 'clinic:id,name']);

        return response()->json(['data' => $expense], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $expense = $this->findOwned($request, $id);
        $data = $this->normalize($request, $this->validated($request));

        $expense->update($data);

        return response()->json(['data' => $expense->load(['category:id,name,color', 'clinic:id,name'])]);
    }

    /** Marca un gasto pendiente como pagado. */
    public function pay(Request $request, int $id): JsonResponse
    {
        $expense = $this->findOwned($request, $id);
        abort_if($expense->status === Expense::CANCELLED, 422, 'El gasto está cancelado.');

        $v = $request->validate([
            'paid_on' => ['nullable', 'date_format:Y-m-d'],
            'payment_method' => ['nullable', 'string', 'max:20'],
        ]);

        $expense->update([
            'status' => Expense::PAID,
            'paid_on' => $v['paid_on'] ?? now()->toDateString(),
            'payment_method' => $v['payment_method'] ?? $expense->payment_method,
        ]);

        return response()->json(['data' => $expense->fresh(['category:id,name,color', 'clinic:id,name'])]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->findOwned($request, $id)->delete(); // soft delete: conserva historial

        return response()->json(null, 204);
    }

    /* ------------------------------------------------------------------ */

    private function findOwned(Request $request, int $id): Expense
    {
        return Expense::query()
            ->whereIn('organization_id', $this->organizationIds($request))
            ->findOrFail($id);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'expense_category_id' => ['required', 'integer'],
            'clinic_id' => ['nullable', 'integer'],
            'supplier' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', Rule::in(['pending', 'paid'])],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'required_if:status,pending'],
            'paid_on' => ['nullable', 'date_format:Y-m-d'],
            'payment_method' => ['nullable', 'string', 'max:20'],
            'reference' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    /** Valida pertenencia (categoría y clínica) y deriva organization_id. */
    private function normalize(Request $request, array $data): array
    {
        $orgIds = $this->organizationIds($request);

        $category = ExpenseCategory::query()
            ->whereIn('organization_id', $orgIds)
            ->where('is_active', true)
            ->find($data['expense_category_id']);
        abort_if(! $category, 422, 'Categoría inválida.');

        if (! empty($data['clinic_id'])) {
            $clinic = Clinic::query()
                ->whereIn('organization_id', $orgIds)
                ->find($data['clinic_id']);
            abort_if(! $clinic || $clinic->organization_id !== $category->organization_id, 422, 'Clínica inválida.');
        }

        $data['organization_id'] = $category->organization_id;

        if ($data['status'] === Expense::PAID) {
            $data['paid_on'] = $data['paid_on'] ?? $data['expense_date'];
        } else {
            $data['paid_on'] = null;
        }

        return $data;
    }
}
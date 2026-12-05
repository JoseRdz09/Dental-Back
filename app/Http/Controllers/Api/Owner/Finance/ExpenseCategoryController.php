<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Owner\Finance;

use App\Http\Controllers\Api\Owner\Finance\Concerns\ResolvesOwnerClinics;
use App\Http\Controllers\Controller;
use App\Models\ExpenseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ExpenseCategoryController extends Controller
{
    use ResolvesOwnerClinics;

    public function index(Request $request): JsonResponse
    {
        $orgIds = $this->organizationIds($request);
        abort_if(empty($orgIds), 403);

        // Primera vez: crea categorías base para que el módulo no arranque vacío.
        foreach ($orgIds as $orgId) {
            if (! ExpenseCategory::where('organization_id', $orgId)->exists()) {
                ExpenseCategory::seedDefaults($orgId);
            }
        }

        $cats = ExpenseCategory::query()
            ->whereIn('organization_id', $orgIds)
            ->orderBy('name')
            ->get(['id', 'organization_id', 'name', 'color', 'type', 'is_active']);

        return response()->json(['data' => $cats]);
    }

    public function store(Request $request): JsonResponse
    {
        $orgIds = $this->organizationIds($request);

        $v = $request->validate([
            'organization_id' => ['nullable', 'integer', Rule::in($orgIds)],
            'name' => ['required', 'string', 'max:80'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'type' => ['required', Rule::in(['fixed', 'variable'])],
        ]);

        $orgId = $v['organization_id'] ?? $orgIds[0];

        $exists = ExpenseCategory::where('organization_id', $orgId)->where('name', $v['name'])->exists();
        abort_if($exists, 422, 'Ya existe una categoría con ese nombre.');

        $cat = ExpenseCategory::create([
            'organization_id' => $orgId,
            'name' => $v['name'],
            'color' => $v['color'] ?? '#64748b',
            'type' => $v['type'],
        ]);

        return response()->json(['data' => $cat], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $cat = ExpenseCategory::whereIn('organization_id', $this->organizationIds($request))->findOrFail($id);

        $v = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'type' => ['sometimes', Rule::in(['fixed', 'variable'])],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $cat->update($v);

        return response()->json(['data' => $cat]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $cat = ExpenseCategory::whereIn('organization_id', $this->organizationIds($request))->findOrFail($id);

        // Con gastos asociados solo se desactiva, para no perder historial.
        if ($cat->expenses()->withTrashed()->exists()) {
            $cat->update(['is_active' => false]);

            return response()->json(['data' => $cat, 'deactivated' => true]);
        }

        $cat->delete();

        return response()->json(null, 204);
    }
}
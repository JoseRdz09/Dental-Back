<?php

namespace App\Http\Controllers\Api\Admin\Prescription;

use App\Http\Controllers\Api\Admin\Concerns\ResolvesClinic;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DentistProfileController extends Controller
{
    use ResolvesClinic;

    public function update(Request $request, int $userId): JsonResponse
    {
        $clinicId = $this->clinic($request)->id;
        $members = fn () => DB::table('clinic_user')->where('clinic_id', $clinicId);

        abort_unless($members()->where('user_id', $request->user()->id)
            ->where('role', 'clinic_admin')->exists(), 403, 'No autorizado.');

        abort_unless($members()->where('user_id', $userId)
            ->where('role', 'dentist')->exists(), 422, 'El usuario no es dentista de esta clínica.');

        $data = $request->validate([
            'professional_license' => 'required|string|max:30',
            'institution' => 'required|string|max:150',
        ]);

        $key = ['user_id' => $userId];
        $exists = DB::table('dentist_profiles')->where($key)->exists();

        DB::table('dentist_profiles')->updateOrInsert($key, [
            ...$data,
            'updated_at' => now(),
            ...($exists ? [] : ['created_at' => now()]),
        ]);

        return response()->json(['message' => 'Datos profesionales guardados.']);
    }
}
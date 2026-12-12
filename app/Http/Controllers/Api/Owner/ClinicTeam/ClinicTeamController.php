<?php

namespace App\Http\Controllers\Api\Owner\ClinicTeam;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ClinicTeamController extends Controller
{
    private const ROLES = ['clinic_admin', 'dentist', 'receptionist', 'assistant', 'cashier'];

    private function activeUser(Request $request): User
    {
        $user = $request->user();
        abort_if(!$user, 401, 'Debes iniciar sesión.');
        abort_if(!$user->is_active, 403, 'Tu cuenta está desactivada.');

        return $user;
    }

    private function isOwner(int $userId, int $clinicId): bool
    {
        return DB::table('clinics as c')
            ->join('organization_user as ou', 'ou.organization_id', '=', 'c.organization_id')
            ->where('c.id', $clinicId)
            ->where('ou.user_id', $userId)
            ->where('ou.role', 'owner')
            ->exists();
    }

    private function isClinicAdmin(int $userId, int $clinicId): bool
    {
        return DB::table('clinic_user')
            ->where('clinic_id', $clinicId)
            ->where('user_id', $userId)
            ->where('role', 'clinic_admin')
            ->exists();
    }

    private function rules(?int $ignoreId = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($ignoreId)],
            'role' => ['required', Rule::in(self::ROLES)],
            // Solo se validan y conservan si el rol es dentist.
            'professional_license' => ['exclude_unless:role,dentist', 'required', 'string', 'max:30'],
            'institution' => ['exclude_unless:role,dentist', 'required', 'string', 'max:150'],
        ];
    }

    private function saveDentistProfile(int $userId, array $data): void
    {
        if ($data['role'] !== 'dentist') {
            return;
        }

        $exists = DB::table('dentist_profiles')->where('user_id', $userId)->exists();

        DB::table('dentist_profiles')->updateOrInsert(['user_id' => $userId], [
            'professional_license' => $data['professional_license'],
            'institution' => $data['institution'],
            'updated_at' => now(),
            ...($exists ? [] : ['created_at' => now()]),
        ]);
    }

    // GET /api/clinics/team
    public function index(Request $request): JsonResponse
    {
        $user = $this->activeUser($request);

        $organizationIds = DB::table('organization_user')
            ->where('user_id', $user->id)->where('role', 'owner')
            ->pluck('organization_id');

        $adminIds = DB::table('clinic_user')
            ->where('user_id', $user->id)->where('role', 'clinic_admin')
            ->pluck('clinic_id');

        // whereIn con una lista vacía no devuelve nada.
        $clinics = DB::table('clinics')
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereIn('organization_id', $organizationIds)
                ->orWhereIn('id', $adminIds))
            ->select(['id', 'name', 'logo_url', 'email', 'phone', 'address', 'status', 'timezone', 'organization_id'])
            ->orderBy('name')
            ->get();

        $team = DB::table('clinic_user as cu')
            ->join('users as u', 'u.id', '=', 'cu.user_id')
            ->leftJoin('dentist_profiles as dp', function ($join) {
                $join->on('dp.user_id', '=', 'u.id')->where('cu.role', '=', 'dentist');
            })
            ->whereIn('cu.clinic_id', $clinics->pluck('id'))
            ->where('u.is_active', true)
            ->whereNull('u.deleted_at')
            ->select([
                'cu.clinic_id', 'cu.user_id', 'u.name', 'u.email', 'cu.role', 'cu.created_at',
                'dp.professional_license', 'dp.institution',
            ])
            ->orderBy('u.name')
            ->get()
            ->groupBy('clinic_id');

        return response()->json([
            'clinics' => $clinics->map(function ($clinic) use ($team) {
                $members = $team->get($clinic->id, collect())->values();

                return [
                    ...((array) $clinic),
                    'team' => ['total' => $members->count(), 'data' => $members],
                ];
            })->values(),
        ]);
    }

    public function store(Request $request, int $clinicId): JsonResponse
    {
        $actor = $this->activeUser($request);
        $isOwner = $this->isOwner($actor->id, $clinicId);

        abort_unless($isOwner || $this->isClinicAdmin($actor->id, $clinicId), 403, 'No tienes permisos para administrar este equipo.');

        $data = $request->validate($this->rules());
        $isAdminRole = $data['role'] === 'clinic_admin';

        abort_if($isAdminRole && !$isOwner, 403, 'Solo el propietario puede crear administradores.');

        $temporaryPassword = $isAdminRole ? Str::random(32) : null;

        $userId = DB::transaction(function () use ($data, $clinicId, $isAdminRole, $temporaryPassword) {
            $userId = DB::table('users')->insertGetId([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($temporaryPassword ?? Str::random(64)),
                'is_active' => true,
                'must_change_password' => $isAdminRole,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('clinic_user')->insert([
                'clinic_id' => $clinicId,
                'user_id' => $userId,
                'role' => $data['role'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->saveDentistProfile($userId, $data);

            return $userId;
        });

        return response()->json([
            'message' => 'Integrante creado correctamente.',
            'user_id' => $userId,
            'temporary_password' => $temporaryPassword,
        ], 201);
    }

    public function update(Request $request, int $clinicId, int $userId): JsonResponse
    {
        $actor = $this->activeUser($request);
        $isOwner = $this->isOwner($actor->id, $clinicId);

        abort_unless($isOwner || $this->isClinicAdmin($actor->id, $clinicId), 403, 'No tienes permisos para administrar este equipo.');

        $member = DB::table('clinic_user')
            ->where('clinic_id', $clinicId)->where('user_id', $userId)->first();

        abort_if(!$member, 404, 'El usuario no pertenece a esta clínica.');
        abort_if(
            !$isOwner && ($userId === (int) $actor->id || $member->role === 'clinic_admin'),
            403,
            'No puedes modificar tu perfil ni el de otro administrador.'
        );

        $data = $request->validate([
            ...$this->rules($userId),
            'generate_temporary_password' => ['sometimes', 'boolean'],
        ]);

        abort_if(!$isOwner && $data['role'] === 'clinic_admin', 403, 'Solo el propietario puede asignar administradores.');

        $generate = (bool) ($data['generate_temporary_password'] ?? false);

        abort_if(
            $generate && (!$isOwner || $member->role !== 'clinic_admin' || $data['role'] !== 'clinic_admin'),
            403,
            'Solo el propietario puede generar contraseñas para administradores.'
        );

        $temporaryPassword = $generate ? Str::random(32) : null;

        DB::transaction(function () use ($data, $clinicId, $userId, $temporaryPassword) {
            DB::table('users')->where('id', $userId)->update([
                'name' => $data['name'],
                'email' => $data['email'],
                'updated_at' => now(),
                ...($temporaryPassword ? [
                    'password' => Hash::make($temporaryPassword),
                    'must_change_password' => true,
                ] : []),
            ]);

            DB::table('clinic_user')
                ->where('clinic_id', $clinicId)->where('user_id', $userId)
                ->update(['role' => $data['role'], 'updated_at' => now()]);

            $this->saveDentistProfile($userId, $data);
        });

        return response()->json([
            'message' => 'Integrante actualizado correctamente.',
            'temporary_password' => $temporaryPassword,
        ]);
    }

    public function destroy(Request $request, int $userId): JsonResponse
    {
        $actor = $this->activeUser($request);

        abort_if((int) $actor->id === $userId, 403, 'No puedes eliminar tu propia cuenta.');

        $target = User::find($userId);
        abort_if(!$target, 404, 'El usuario no existe o ya fue eliminado.');

        $memberships = DB::table('clinic_user')->where('user_id', $userId)->get();

        $asOwner = $memberships->contains(fn ($m) => $this->isOwner($actor->id, $m->clinic_id));
        // Un administrador no puede eliminar a otro administrador.
        $asAdmin = !$memberships->contains('role', 'clinic_admin')
            && $memberships->contains(fn ($m) => $this->isClinicAdmin($actor->id, $m->clinic_id));

        abort_unless($asOwner || $asAdmin, 403, 'No tienes permisos para eliminar este usuario.');

        DB::transaction(function () use ($target) {
            $target->is_active = false;
            $target->save();
            $target->delete();
        });

        return response()->json([
            'message' => 'Usuario eliminado correctamente.',
            'user_id' => $target->id,
            'deleted_at' => $target->deleted_at,
        ]);
    }
}
<?php

namespace App\Http\Controllers\Api\Admin\Prescription;

use App\Http\Controllers\Api\Admin\Concerns\ResolvesClinic;
use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\Prescription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PrescriptionController extends Controller
{
    use ResolvesClinic;

    // Clínica del usuario logueado, validando rol y paciente.
    private function clinicFor(Request $request, Patient $patient): Clinic
    {
        $clinic = $this->clinic($request);

        $isAdmin = DB::table('clinic_user')
            ->where('clinic_id', $clinic->id)
            ->where('user_id', $request->user()->id)
            ->where('role', 'clinic_admin')
            ->exists();

        abort_unless(
            $isAdmin && (int) $patient->clinic_id === (int) $clinic->id,
            403,
            'No tienes acceso a este paciente.'
        );

        return $clinic;
    }

    // Dentistas activos de una clínica con sus datos profesionales.
    private function dentists(int $clinicId): Collection
    {
        return DB::table('clinic_user as cu')
            ->join('users as u', 'u.id', '=', 'cu.user_id')
            ->leftJoin('dentist_profiles as dp', 'dp.user_id', '=', 'u.id')
            ->where('cu.clinic_id', $clinicId)
            ->where('cu.role', 'dentist')
            ->where('u.is_active', true)
            ->whereNull('u.deleted_at')
            ->select([
                'u.id',
                'u.name',
                'u.email',
                'dp.professional_license',
                'dp.institution',
            ])
            ->orderBy('u.name')
            ->get();
    }

    // GET /api/patients/{patient}/prescriptions
    public function index(Request $request, Patient $patient): JsonResponse
    {
        $clinic = $this->clinicFor($request, $patient);

        return response()->json([
            'clinic_name' => $clinic->name,
            'doctors' => $this->dentists((int) $clinic->id),
            'data' => Prescription::with('items')
                ->where('clinic_id', $clinic->id)
                ->where('patient_id', $patient->id)
                ->latest('id')
                ->get(),
        ]);
    }

    // POST /api/patients/{patient}/prescriptions
    public function store(Request $request, Patient $patient): JsonResponse
    {
        $clinic = $this->clinicFor($request, $patient);

        abort_if($patient->status !== 'active', 422, 'El paciente está inactivo.');

        $data = $request->validate([
            'doctor_id' => 'required|integer',
            'diagnosis' => 'required|string|max:500',
            'allergies' => 'nullable|string|max:300',
            'weight' => 'nullable|numeric|min:0.5|max:500',
            'instructions' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1|max:10',
            'items.*.medication' => 'required|string|max:150',
            'items.*.presentation' => 'required|string|max:100',
            'items.*.dose' => 'required|string|max:100',
            'items.*.route' => 'required|string|max:50',
            'items.*.frequency' => 'required|string|max:100',
            'items.*.duration' => 'required|string|max:100',
        ]);

        // El doctor debe ser un dentista activo de esta clínica.
        $doctor = $this->dentists((int) $clinic->id)
            ->firstWhere('id', (int) $data['doctor_id']);

        abort_if(! $doctor, 422, 'El doctor no es un dentista activo de esta clínica.');

        abort_if(
            ! $doctor->professional_license || ! $doctor->institution,
            422,
            'El doctor no tiene cédula o institución registrada.'
        );

        // Los datos del doctor salen de la base, no del cliente.
        $data['doctor_name'] = $doctor->name;
        $data['doctor_license'] = $doctor->professional_license;
        $data['doctor_institution'] = $doctor->institution;

        $prescription = DB::transaction(function () use ($data, $clinic, $patient, $request) {
            $prescription = Prescription::create([
                ...collect($data)->except('items')->all(),
                'clinic_id' => $clinic->id,
                'patient_id' => $patient->id,
                'created_by' => $request->user()->id,
                'issued_at' => now(),
            ]);

            $prescription->forceFill([
                'folio' => 'REC-' . str_pad((string) $prescription->id, 6, '0', STR_PAD_LEFT),
            ])->save();

            $prescription->items()->createMany($data['items']);

            return $prescription;
        });

        return response()->json([
            'message' => 'Receta generada correctamente.',
            'prescription' => $prescription->load('items'),
        ], 201);
    }
}
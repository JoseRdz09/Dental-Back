<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Prescription extends Model
{
    protected $fillable = [
        'clinic_id', 'patient_id', 'created_by', 'doctor_name', 'doctor_license',
        'doctor_institution', 'diagnosis', 'allergies', 'weight', 'instructions', 'issued_at',
    ];

    protected $casts = ['issued_at' => 'datetime'];

    public function items()
    {
        return $this->hasMany(PrescriptionItem::class)->orderBy('id');
    }
}
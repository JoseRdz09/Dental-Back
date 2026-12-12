<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PrescriptionItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['medication', 'presentation', 'dose', 'route', 'frequency', 'duration'];
}

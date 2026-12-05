<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    protected $fillable = ['organization_id', 'name', 'color', 'type', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public const DEFAULTS = [
        ['Renta / alquiler', '#0ea5e9', 'fixed'],
        ['Nómina y honorarios', '#8b5cf6', 'fixed'],
        ['Insumos médicos', '#10b981', 'variable'],
        ['Servicios (luz, agua, internet)', '#f59e0b', 'fixed'],
        ['Marketing', '#ec4899', 'variable'],
        ['Mantenimiento y equipo', '#64748b', 'variable'],
        ['Impuestos', '#ef4444', 'fixed'],
        ['Otros', '#94a3b8', 'variable'],
    ];

    public static function seedDefaults(int $organizationId): void
    {
        foreach (self::DEFAULTS as [$name, $color, $type]) {
            self::firstOrCreate(
                ['organization_id' => $organizationId, 'name' => $name],
                ['color' => $color, 'type' => $type]
            );
        }
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }
}
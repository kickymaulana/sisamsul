<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

#[Fillable(['factory_id', 'user_id', 'responsibility'])]
class FactoryAssignment extends Model
{
    public const RESPONSIBILITIES = ['qc', 'fqc_spv', 'qc_manager', 'factory_manager'];

    protected static function booted(): void
    {
        static::saving(function (self $assignment) {
            $member = User::find($assignment->user_id);
            $role = match ($assignment->responsibility) {
                'qc' => 'Quality Control',
                'fqc_spv' => 'Supervisor',
                'qc_manager' => 'QC Manager',
                'factory_manager' => 'Factory Manager',
                default => null,
            };
            if (! $role || ! $member || $member->hasRole('admin') || ! $member->hasRole($role)
                || ! $member->factories()->where('factories.id', $assignment->factory_id)->exists()) {
                throw ValidationException::withMessages(['assignments' => 'Pilih anggota pabrik dengan peran sesuai; admin tidak dapat menjadi penandatangan.']);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function factory(): BelongsTo
    {
        return $this->belongsTo(Factory::class);
    }
}

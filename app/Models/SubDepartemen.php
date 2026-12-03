<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Table('sub_departemen')]
#[Fillable(['departemen_id', 'nama', 'urutan'])]
class SubDepartemen extends Model
{
    use BelongsToFactory;

    public function canManage(): bool
    {
        return $this->factory_id !== null || auth()->user()?->hasRole('admin');
    }

    public function isUsed(): bool
    {
        return DepartemenTerlibat::withoutGlobalScopes()->where('sub_departemen_id', $this->id)->exists();
    }

    public function departemen(): BelongsTo
    {
        return $this->belongsTo(Departemen::class, 'departemen_id');
    }
}

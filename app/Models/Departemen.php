<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Table('departemen')]
#[Fillable(['nama'])]
class Departemen extends Model
{
    use BelongsToFactory;

    public function canManage(): bool
    {
        return $this->factory_id !== null || auth()->user()?->hasRole('admin');
    }

    public function isUsed(): bool
    {
        return $this->subDepartemens()->withoutGlobalScopes()->exists()
            || $this->factoryUsers()->withoutGlobalScopes()->exists()
            || $this->users()->withoutGlobalScopes()->exists();
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function factoryUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'factory_user', 'departemen_id', 'user_id')
            ->withPivot('factory_id')
            ->distinct();
    }

    public function subDepartemens(): HasMany
    {
        return $this->hasMany(SubDepartemen::class, 'departemen_id', 'id');
    }
}

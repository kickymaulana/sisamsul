<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table('samples')]
#[Fillable([
    'factory_id',
    'kode_sample',
    'diajukan_oleh',
    'kepada',
    'customer',
    'model',
    'spesifikasi',
])]
class Sample extends Model
{
    use BelongsToFactory;

    public function formulir()
    {
        return $this->hasMany(Formulir::class, 'sampel_id', 'id');
    }
}

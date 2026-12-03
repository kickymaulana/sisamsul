<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

trait BelongsToFactory
{
    public static function bootBelongsToFactory(): void
    {
        static::addGlobalScope('factory', function (Builder $query) {
            $column = $query->getModel()->qualifyColumn('factory_id');
            $query->where(function (Builder $query) use ($column) {
                $query->whereIn($column, FactoryAccess::ids());
                if (in_array($query->getModel()->getTable(), ['departemen', 'sub_departemen'], true) && FactoryAccess::ids() !== []) {
                    $query->orWhereNull($column);
                }
            });
        });

        static::saving(function ($model) {
            $table = $model->getTable();
            if ($model->exists && in_array($table, ['departemen', 'sub_departemen'], true) && $model->getOriginal('factory_id') === null) {
                abort_unless(auth()->user()?->hasRole('admin'), 403);
            }
            if ($table === 'formulirs') {
                $sample = Sample::findOrFail($model->sampel_id);
                if ($model->exists && (int) $model->factory_id !== (int) $sample->factory_id) {
                    throw ValidationException::withMessages(['sampel_id' => 'Sampel harus berasal dari pabrik formulir yang sama.']);
                }
                $model->factory_id = $sample->factory_id;
            } elseif ($table === 'departemen_terlibat') {
                $form = Formulir::findOrFail($model->formulir_id);
                $sub = SubDepartemen::findOrFail($model->sub_departemen_id);
                if ($sub->factory_id !== null && (int) $sub->factory_id !== (int) $form->factory_id) {
                    throw ValidationException::withMessages(['sub_departemen_id' => 'Sub-departemen tidak melayani pabrik formulir.']);
                }
                $model->factory_id = $form->factory_id;
            } elseif ($table === 'sub_departemen') {
                $parent = Departemen::findOrFail($model->departemen_id);
                $model->factory_id = $parent->factory_id;
                if (! $model->exists) {
                    $model->code = trim(preg_replace('/[^A-Z0-9]+/', '_', strtoupper($model->nama)), '_');
                }
            }

            if (! $model->exists && $table === 'departemen' && ! $model->factory_id) {
                $ids = FactoryAccess::ids();
                if (count($ids) !== 1) {
                    throw ValidationException::withMessages(['factory_id' => 'Pilih satu pabrik untuk membuat departemen.']);
                }
                $model->factory_id = $ids[0];
            }
            if (! $model->factory_id && ! in_array($table, ['departemen', 'sub_departemen'], true)) {
                $ids = FactoryAccess::ids();
                if (count($ids) !== 1) {
                    throw ValidationException::withMessages(['factory_id' => 'Pilih pabrik terlebih dahulu.']);
                }
                $model->factory_id = $ids[0];
            }
            if ($model->factory_id) {
                FactoryAccess::authorize((int) $model->factory_id);
            } else {
                abort_unless(auth()->user()?->hasRole('admin'), 403);
            }
            if ($model->exists && $model->isDirty('factory_id')) {
                throw ValidationException::withMessages(['factory_id' => 'Perubahan pabrik belum didukung. Buat data pada pabrik tujuan.']);
            }
        });

        static::deleting(function ($model) {
            if ($model->factory_id) {
                FactoryAccess::authorize((int) $model->factory_id);
            } else {
                abort_unless(auth()->user()?->hasRole('admin'), 403);
            }
        });
    }

    public function factory(): BelongsTo
    {
        return $this->belongsTo(Factory::class);
    }
}

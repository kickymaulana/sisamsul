<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicate = DB::table('samples')->select('kode_sample')->groupBy('kode_sample')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicate) {
            throw new RuntimeException('Kode sampel lama duplikat. Selesaikan audit duplikasi sebelum migrasi multi-pabrik.');
        }
        $orphans = [
            'users.departemen_id' => DB::table('users')->whereNotNull('departemen_id')->whereNotExists(fn ($query) => $query->selectRaw('1')->from('departemen')->whereColumn('departemen.id', 'users.departemen_id'))->exists(),
            'sub_departemen.departemen_id' => DB::table('sub_departemen')->whereNotExists(fn ($query) => $query->selectRaw('1')->from('departemen')->whereColumn('departemen.id', 'sub_departemen.departemen_id'))->exists(),
            'formulirs.sampel_id' => DB::table('formulirs')->whereNotExists(fn ($query) => $query->selectRaw('1')->from('samples')->whereColumn('samples.id', 'formulirs.sampel_id'))->exists(),
            'departemen_terlibat.formulir_id' => DB::table('departemen_terlibat')->whereNotExists(fn ($query) => $query->selectRaw('1')->from('formulirs')->whereColumn('formulirs.id', 'departemen_terlibat.formulir_id'))->exists(),
            'departemen_terlibat.sub_departemen_id' => DB::table('departemen_terlibat')->whereNotExists(fn ($query) => $query->selectRaw('1')->from('sub_departemen')->whereColumn('sub_departemen.id', 'departemen_terlibat.sub_departemen_id'))->exists(),
        ];
        $invalidRelations = array_keys(array_filter($orphans));
        if ($invalidRelations !== []) {
            throw new RuntimeException('Relasi orphan ditemukan: '.implode(', ', $invalidRelations).'. Pulihkan integritas atau cadangan sebelum migrasi.');
        }

        Schema::create('factories', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->timestamps();
        });

        foreach (['DALU1', 'DALU2'] as $code) {
            DB::table('factories')->insert(['code' => $code, 'name' => $code, 'created_at' => now(), 'updated_at' => now()]);
        }

        $dalu1 = DB::table('factories')->where('code', 'DALU1')->value('id');
        $dalu2 = DB::table('factories')->where('code', 'DALU2')->value('id');

        foreach (['users', 'departemen', 'sub_departemen', 'samples', 'formulirs', 'departemen_terlibat'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('factory_id')->nullable()->constrained('factories')->restrictOnDelete();
            });
            DB::table($name)->update(['factory_id' => $dalu1]);
        }

        Schema::table('sub_departemen', function (Blueprint $table) {
            $table->string('code')->nullable()->index();
        });
        foreach (DB::table('sub_departemen')->get(['id', 'nama']) as $sub) {
            $code = trim(preg_replace('/[^A-Z0-9]+/', '_', strtoupper($sub->nama)), '_');
            DB::table('sub_departemen')->where('id', $sub->id)->update(['code' => $code]);
        }

        $shared = DB::table('sub_departemen')->whereIn('code', ['MOULD_DESIGN', 'WORKING_MOULD', 'GLAZE'])->pluck('departemen_id');
        DB::table('departemen')->whereIn('id', $shared)->update(['factory_id' => null]);
        DB::table('sub_departemen')->whereIn('departemen_id', $shared)->update(['factory_id' => null]);

        Schema::create('factory_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('departemen_id')->nullable()->constrained('departemen')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['factory_id', 'user_id']);
        });
        Schema::create('factory_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('responsibility');
            $table->timestamps();
            $table->unique(['factory_id', 'responsibility', 'user_id']);
            $table->foreign(['factory_id', 'user_id'])->references(['factory_id', 'user_id'])->on('factory_user')->cascadeOnDelete();
        });

        $verified = [2 => ['Afrida Hanum', 'qc_manager'], 3 => ['Parinton Silaen', 'factory_manager'], 4 => ['Marzuki Ilham', 'qc'], 5 => ['Sarah halawa', 'qc'], 32 => ['Dina', 'fqc_spv']];
        foreach (DB::table('users')->get(['id', 'name', 'departemen_id']) as $user) {
            $membership = ['factory_id' => $dalu1, 'user_id' => $user->id, 'departemen_id' => $user->departemen_id, 'created_at' => now(), 'updated_at' => now()];
            DB::table('factory_user')->insert($membership);
            $mapping = $verified[$user->id] ?? null;
            $confirmed = $mapping && $mapping[0] === $user->name;
            if ($shared->contains($user->departemen_id) || ($confirmed && $mapping[1] === 'qc')) {
                DB::table('factory_user')->insert(array_replace($membership, ['factory_id' => $dalu2, 'departemen_id' => $shared->contains($user->departemen_id) ? $user->departemen_id : null]));
            }
            if ($confirmed) {
                DB::table('factory_assignments')->insert(['factory_id' => $dalu1, 'user_id' => $user->id, 'responsibility' => $mapping[1], 'created_at' => now(), 'updated_at' => now()]);
                if ($mapping[1] === 'qc') {
                    DB::table('factory_assignments')->insert(['factory_id' => $dalu2, 'user_id' => $user->id, 'responsibility' => 'qc', 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }

        foreach (Schema::getIndexes('samples') as $index) {
            if ($index['unique'] && $index['columns'] === ['kode_sample']) {
                Schema::table('samples', fn (Blueprint $table) => $table->dropUnique($index['name']));
            }
        }
        Schema::table('samples', fn (Blueprint $table) => $table->unique(['factory_id', 'kode_sample']));
    }

    public function down(): void
    {
        throw new LogicException('Migrasi multi-pabrik tidak boleh dibatalkan otomatis; pulihkan cadangan terverifikasi agar riwayat lintas pabrik tidak hilang.');
    }
};

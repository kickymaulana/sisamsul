<?php

namespace Tests\Feature;

use App\Models\Factory;
use App\Models\User;
use App\Notifications\SampelSiapDiproses;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FactoryUiPayloadIsolationTest extends TestCase
{
    private Factory $first;

    private Factory $second;

    private User $qc;

    private int $localDepartment;

    private int $localSubDepartment;

    private int $sharedSubDepartment;

    private int $foreignSubDepartment;

    private int $localSample;

    private int $foreignSample;

    private int $formulir;

    private int $task;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['services.wa_gateway.enabled' => false]);
        Http::preventStrayRequests();
        Http::fake();
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);

        Role::create(['name' => 'Quality Control']);
        $this->first = Factory::where('code', 'DALU1')->firstOrFail();
        $this->second = Factory::where('code', 'DALU2')->firstOrFail();

        $this->localDepartment = $this->department($this->first->id, 'LOKAL DALU1');
        $sharedDepartment = $this->department(null, 'BERSAMA');
        $foreignDepartment = $this->department($this->second->id, 'LOKAL DALU2');
        $this->localSubDepartment = $this->subDepartment($this->first->id, $this->localDepartment, 'LOCAL_DALU1', 'Lokal DALU1', 1);
        $this->sharedSubDepartment = $this->subDepartment(null, $sharedDepartment, 'SHARED', 'Bersama', 2);
        $this->foreignSubDepartment = $this->subDepartment($this->second->id, $foreignDepartment, 'LOCAL_DALU2', 'Lokal DALU2', 3);

        $this->qc = User::factory()->create([
            'name' => 'QC Dua Pabrik',
            'username' => 'qc-payload-isolation',
            'email' => 'qc-payload-isolation@example.test',
            'whatsapp' => '628100000099',
        ]);
        $this->qc->assignRole('Quality Control');
        $this->qc->factories()->attach($this->first->id, ['departemen_id' => $this->localDepartment]);
        $this->qc->factories()->attach($this->second->id, ['departemen_id' => $foreignDepartment]);

        $this->actingAs($this->qc);
        $this->localSample = $this->sample($this->first->id, 'SAMPLE-DALU1');
        $this->foreignSample = $this->sample($this->second->id, 'SAMPLE-DALU2');
        $this->formulir = DB::table('formulirs')->insertGetId([
            'factory_id' => $this->first->id,
            'sampel_id' => $this->localSample,
            'size' => 'M',
            'qty_sampel_kirim' => 1,
            'running_ke' => 1,
            'tanggal_permintaan' => now()->toDateString(),
            'status' => 'Draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->task = DB::table('departemen_terlibat')->insertGetId([
            'factory_id' => $this->first->id,
            'formulir_id' => $this->formulir,
            'sub_departemen_id' => $this->localSubDepartment,
            'qty' => 4,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_formulir_edit_only_offers_samples_from_its_factory_for_qc_with_two_memberships(): void
    {
        $response = $this->get(route('formulirs.edit', $this->formulir))->assertOk();

        $this->assertSame([$this->localSample], collect($response->inertiaProps('list_samples'))->pluck('id')->all());
        $this->assertSame('DALU1', $response->inertiaProps('list_samples.0.factory.code'));
        $this->assertSame('DALU1', $response->inertiaProps('formulir.factory.code'));
        $this->assertNotContains($this->foreignSample, collect($response->inertiaProps('list_samples'))->pluck('id')->all());
    }

    public function test_department_create_edit_options_and_mutations_enforce_form_factory_or_shared(): void
    {
        foreach (['formulirs.departemen.create', 'formulirs.departemen.edit'] as $routeName) {
            $parameters = $routeName === 'formulirs.departemen.create'
                ? ['formulir' => $this->formulir]
                : ['formulir' => $this->formulir, 'departemen_terlibat' => $this->task];
            $response = $this->get(route($routeName, $parameters))->assertOk();
            $ids = collect($response->inertiaProps('list_sub_departemen'))->pluck('id')->all();

            $this->assertContains($this->localSubDepartment, $ids);
            $this->assertContains($this->sharedSubDepartment, $ids);
            $this->assertNotContains($this->foreignSubDepartment, $ids);
            $this->assertSame('DALU1', $response->inertiaProps('formulir.factory.code'));
        }

        $this->post(route('formulirs.departemen.store', $this->formulir), [
            'sub_departemen_id' => $this->foreignSubDepartment,
            'qty' => 8,
            'item_pemeriksaan' => [['item' => 'Asing']],
            'data_tambahan' => ['asing' => true],
        ])->assertSessionHasErrors('sub_departemen_id');

        $this->assertDatabaseCount('departemen_terlibat', 1);
        $this->put(route('formulirs.departemen.update', [
            'formulir' => $this->formulir,
            'departemen_terlibat' => $this->task,
        ]), [
            'sub_departemen_id' => $this->foreignSubDepartment,
            'qty' => 9,
            'item_pemeriksaan' => [['item' => 'Mutasi asing']],
            'data_tambahan' => ['asing' => true],
        ])->assertSessionHasErrors('sub_departemen_id');

        $this->assertDatabaseHas('departemen_terlibat', [
            'id' => $this->task,
            'factory_id' => $this->first->id,
            'sub_departemen_id' => $this->localSubDepartment,
            'qty' => 4,
            'item_pemeriksaan' => null,
            'data_tambahan' => null,
        ]);
    }

    public function test_focused_detail_payloads_include_factory_labels(): void
    {
        $this->assertSame('DALU1', $this->get(route('formulirs.preview', $this->formulir))->assertOk()->inertiaProps('formulir.factory.code'));
        $this->assertSame('DALU1', $this->get(route('tugas.produksi.edit', $this->task))->assertOk()->inertiaProps('formulir.factory.code'));
        $this->assertSame('DALU1', $this->get(route('tugas.produksi.show', $this->task))->assertOk()->inertiaProps('formulir.factory.code'));
        $this->assertSame('DALU1', $this->get(route('persetujuan.manager.show', $this->formulir))->assertOk()->inertiaProps('formulir.factory.code'));
        $this->assertSame('DALU1', $this->get(route('samples.show', $this->localSample))->assertOk()->inertiaProps('sample.factory.code'));

        $this->qc->notify(new SampelSiapDiproses('Uji label pabrik', route('formulirs.show', $this->formulir), $this->first->id));
        $notificationResponse = $this->get(route('notifikasi.index'))->assertOk();
        $this->assertSame('DALU1', $notificationResponse->inertiaProps('notifikasi.data.0.factory.code'));
        $this->assertSame('DALU1', $notificationResponse->inertiaProps('notifikasi.data.0.factory.name'));
    }

    private function department(?int $factoryId, string $name): int
    {
        return DB::table('departemen')->insertGetId([
            'factory_id' => $factoryId,
            'nama' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function subDepartment(?int $factoryId, int $departmentId, string $code, string $name, int $order): int
    {
        return DB::table('sub_departemen')->insertGetId([
            'factory_id' => $factoryId,
            'departemen_id' => $departmentId,
            'code' => $code,
            'nama' => $name,
            'urutan' => $order,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function sample(int $factoryId, string $code): int
    {
        return DB::table('samples')->insertGetId([
            'factory_id' => $factoryId,
            'kode_sample' => $code,
            'diajukan_oleh' => 'QC',
            'kepada' => 'QC',
            'customer' => 'Customer '.$code,
            'model' => 'Model',
            'spesifikasi' => 'Spec',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

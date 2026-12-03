<?php

namespace Tests\Feature;

use App\Models\Factory;
use App\Models\Formulir;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FormulirCopyRunningTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
        $app['config']->set('services.wa_gateway.enabled', false);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Http::preventStrayRequests();
        Http::fake();
        Role::create(['name' => 'Quality Control']);
    }

    public function test_later_running_copies_own_factory_configuration_and_resets_workflow_state(): void
    {
        $factory = Factory::where('code', 'DALU1')->firstOrFail();
        $qc = $this->qcUser('copy-own', [$factory->id]);
        $signer = User::factory()->create(['username' => 'copy-signer', 'whatsapp' => '62810000002']);
        [$sample, $subDepartment] = $this->sampleAndSubDepartment($factory, 'COPY-OWN', 'OWN-STAGE');
        $oldForm = $this->form($factory, $sample, 1);
        $oldTask = DB::table('departemen_terlibat')->insertGetId([
            'factory_id' => $factory->id,
            'formulir_id' => $oldForm,
            'sub_departemen_id' => $subDepartment,
            'tanggal_diterima' => '2026-11-01 08:00:00',
            'diterima_oleh' => $signer->id,
            'tanggal_selesai' => '2026-11-01 09:00:00',
            'qty' => 17,
            'paraf_qc' => $signer->id,
            'paraf_spv' => $signer->id,
            'data_tambahan' => json_encode(['mesin' => 'A-17', 'suhu' => 120]),
            'item_pemeriksaan' => json_encode([['item' => 'Ketebalan', 'spec' => '10 mm', 'actual' => '9.8 mm']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($qc)->post('/formulirs/create', $this->payload($sample, 2))
            ->assertRedirect(route('formulirs.index'))
            ->assertSessionHas('success');

        $newForm = Formulir::where('sampel_id', $sample)->where('running_ke', 2)->sole();
        $newTask = DB::table('departemen_terlibat')->where('formulir_id', $newForm->id)->sole();
        $this->assertSame($factory->id, (int) $newForm->factory_id);
        $this->assertSame($factory->id, (int) $newTask->factory_id);
        $this->assertSame($subDepartment, (int) $newTask->sub_departemen_id);
        $this->assertSame(0, (int) $newTask->qty);
        $this->assertNull($newTask->tanggal_diterima);
        $this->assertNull($newTask->tanggal_selesai);
        $this->assertNull($newTask->diterima_oleh);
        $this->assertNull($newTask->paraf_qc);
        $this->assertNull($newTask->paraf_spv);
        $this->assertSame(['mesin' => 'A-17', 'suhu' => 120], json_decode($newTask->data_tambahan, true));
        $this->assertSame([['item' => 'Ketebalan', 'spec' => '10 mm', 'actual' => '']], json_decode($newTask->item_pemeriksaan, true));
        $this->assertDatabaseCount('departemen_terlibat', 2);
        $this->assertDatabaseHas('departemen_terlibat', [
            'id' => $oldTask,
            'factory_id' => $factory->id,
            'formulir_id' => $oldForm,
            'tanggal_diterima' => '2026-11-01 08:00:00',
            'tanggal_selesai' => '2026-11-01 09:00:00',
            'diterima_oleh' => $signer->id,
            'qty' => 17,
            'paraf_qc' => $signer->id,
            'paraf_spv' => $signer->id,
        ]);
        $oldTaskJson = DB::table('departemen_terlibat')->where('id', $oldTask)->sole();
        $this->assertSame(['mesin' => 'A-17', 'suhu' => 120], json_decode($oldTaskJson->data_tambahan, true));
        $this->assertSame([['item' => 'Ketebalan', 'spec' => '10 mm', 'actual' => '9.8 mm']], json_decode($oldTaskJson->item_pemeriksaan, true));
        Http::assertNothingSent();
    }

    public function test_foreign_sample_and_foreign_prior_form_are_not_cloned(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $qc = $this->qcUser('copy-boundary', [$first->id]);
        [$localSample] = $this->sampleAndSubDepartment($first, 'LOCAL-ONLY', 'LOCAL-STAGE');
        [$foreignSample, $foreignSubDepartment] = $this->sampleAndSubDepartment($second, 'FOREIGN-ONLY', 'FOREIGN-STAGE');

        $this->actingAs($qc)->post('/formulirs/create', $this->payload($foreignSample, 2))
            ->assertRedirect()
            ->assertSessionHasErrors('error');
        $this->assertDatabaseCount('formulirs', 0);

        $foreignPrior = $this->form($second, $localSample, 1);
        $foreignTask = DB::table('departemen_terlibat')->insertGetId([
            'factory_id' => $second->id,
            'formulir_id' => $foreignPrior,
            'sub_departemen_id' => $foreignSubDepartment,
            'qty' => 8,
            'data_tambahan' => json_encode(['rahasia' => 'DALU2']),
            'item_pemeriksaan' => json_encode([['item' => 'Asing', 'spec' => 'X', 'actual' => 'Y']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->post('/formulirs/create', $this->payload($localSample, 2))
            ->assertRedirect(route('formulirs.index'))
            ->assertSessionHas('success');

        $newForm = Formulir::where('sampel_id', $localSample)->where('running_ke', 2)->sole();
        $this->assertSame($first->id, (int) $newForm->factory_id);
        $this->assertSame(0, DB::table('departemen_terlibat')->where('formulir_id', $newForm->id)->count());
        $this->assertDatabaseCount('departemen_terlibat', 1);
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $foreignTask, 'qty' => 8, 'factory_id' => $second->id]);
        Http::assertNothingSent();
    }

    public function test_same_sample_code_in_two_factories_copies_only_selected_sample_history(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $qc = $this->qcUser('copy-same-code', [$first->id, $second->id]);
        [$firstSample, $firstSubDepartment] = $this->sampleAndSubDepartment($first, 'SAME-CODE', 'FIRST-STAGE');
        [$secondSample, $secondSubDepartment] = $this->sampleAndSubDepartment($second, 'SAME-CODE', 'SECOND-STAGE');
        $firstForm = $this->form($first, $firstSample, 1);
        $secondForm = $this->form($second, $secondSample, 1);
        DB::table('departemen_terlibat')->insert([
            ['factory_id' => $first->id, 'formulir_id' => $firstForm, 'sub_departemen_id' => $firstSubDepartment, 'qty' => 4, 'data_tambahan' => json_encode(['asal' => 'DALU1']), 'item_pemeriksaan' => json_encode([['item' => 'Satu', 'spec' => 'A', 'actual' => 'lama']]), 'created_at' => now(), 'updated_at' => now()],
            ['factory_id' => $second->id, 'formulir_id' => $secondForm, 'sub_departemen_id' => $secondSubDepartment, 'qty' => 5, 'data_tambahan' => json_encode(['asal' => 'DALU2']), 'item_pemeriksaan' => json_encode([['item' => 'Dua', 'spec' => 'B', 'actual' => 'asing']]), 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->actingAs($qc)->post('/formulirs/create', $this->payload($firstSample, 2))
            ->assertRedirect(route('formulirs.index'));

        $newForm = Formulir::where('sampel_id', $firstSample)->where('running_ke', 2)->sole();
        $newTask = DB::table('departemen_terlibat')->where('formulir_id', $newForm->id)->sole();
        $this->assertSame($first->id, (int) $newTask->factory_id);
        $this->assertSame($firstSubDepartment, (int) $newTask->sub_departemen_id);
        $this->assertSame(['asal' => 'DALU1'], json_decode($newTask->data_tambahan, true));
        $this->assertSame([['item' => 'Satu', 'spec' => 'A', 'actual' => '']], json_decode($newTask->item_pemeriksaan, true));
        $this->assertDatabaseCount('departemen_terlibat', 3);
        $this->assertSame(1, DB::table('departemen_terlibat')->where('factory_id', $second->id)->count());
        Http::assertNothingSent();
    }

    public function test_first_running_does_not_clone_existing_department_configuration(): void
    {
        $factory = Factory::where('code', 'DALU1')->firstOrFail();
        $qc = $this->qcUser('copy-running-one', [$factory->id]);
        [$sample, $subDepartment] = $this->sampleAndSubDepartment($factory, 'RUNNING-ONE', 'RUNNING-ONE-STAGE');
        $oldForm = $this->form($factory, $sample, 3);
        DB::table('departemen_terlibat')->insert([
            'factory_id' => $factory->id,
            'formulir_id' => $oldForm,
            'sub_departemen_id' => $subDepartment,
            'qty' => 9,
            'data_tambahan' => json_encode(['template' => true]),
            'item_pemeriksaan' => json_encode([['item' => 'Tidak disalin', 'spec' => 'N/A', 'actual' => 'isi']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($qc)->post('/formulirs/create', $this->payload($sample, 1))
            ->assertRedirect(route('formulirs.index'));

        $newForm = Formulir::where('sampel_id', $sample)->where('running_ke', 1)->sole();
        $this->assertSame(0, DB::table('departemen_terlibat')->where('formulir_id', $newForm->id)->count());
        $this->assertDatabaseCount('departemen_terlibat', 1);
        Http::assertNothingSent();
    }

    private function qcUser(string $username, array $factoryIds): User
    {
        $user = User::factory()->create(['username' => $username, 'whatsapp' => '62810000001']);
        $user->assignRole('Quality Control');
        $user->factories()->attach($factoryIds);

        return $user;
    }

    private function sampleAndSubDepartment(Factory $factory, string $sampleCode, string $stageCode): array
    {
        $department = DB::table('departemen')->insertGetId(['factory_id' => $factory->id, 'nama' => $stageCode, 'created_at' => now(), 'updated_at' => now()]);
        $subDepartment = DB::table('sub_departemen')->insertGetId(['factory_id' => $factory->id, 'departemen_id' => $department, 'code' => $stageCode, 'nama' => $stageCode, 'urutan' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $sample = DB::table('samples')->insertGetId(['factory_id' => $factory->id, 'kode_sample' => $sampleCode, 'diajukan_oleh' => 'QC', 'kepada' => 'QC', 'customer' => 'Pelanggan', 'model' => 'Model', 'spesifikasi' => 'Spec', 'created_at' => now(), 'updated_at' => now()]);

        return [$sample, $subDepartment];
    }

    private function form(Factory $factory, int $sample, int $running): int
    {
        return DB::table('formulirs')->insertGetId(['factory_id' => $factory->id, 'sampel_id' => $sample, 'size' => 'M', 'qty_sampel_kirim' => 1, 'running_ke' => $running, 'tanggal_permintaan' => '2026-12-03', 'status' => 'Proses', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function payload(int $sample, int $running): array
    {
        return ['sampel_id' => $sample, 'size' => 'M', 'qty_sampel_kirim' => 2, 'running_ke' => $running, 'tanggal_permintaan' => '2026-12-03', 'status' => 'Draft'];
    }
}

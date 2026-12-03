<?php

namespace Tests\Feature;

use App\Models\Factory;
use App\Models\FactoryAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Dalu1ProductionWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['services.wa_gateway.enabled' => false]);
        Http::preventStrayRequests();
        Http::fake();
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        foreach (['Quality Control', 'Supervisor', 'QC Manager', 'Factory Manager', 'admin'] as $role) {
            Role::create(['name' => $role]);
        }
    }

    public function test_dalu1_qs_oven_bongkar_fqc_sequence_and_final_approval(): void
    {
        $factory = Factory::where('code', 'DALU1')->firstOrFail();
        $qc = $this->user('qc', 'Quality Control');
        $spv = $this->user('spv', 'Supervisor');
        $qcManager = $this->user('qc-manager', 'QC Manager');
        $factoryManager = $this->user('factory-manager', 'Factory Manager');
        $qc->factories()->attach($factory);
        $spv->factories()->attach($factory);
        $qcManager->factories()->attach($factory);
        $factoryManager->factories()->attach($factory);
        $this->assign($factory, $qc, 'qc');
        $this->assign($factory, $spv, 'fqc_spv');
        $this->assign($factory, $qcManager, 'qc_manager');
        $this->assign($factory, $factoryManager, 'factory_manager');

        $oven = DB::table('departemen')->insertGetId(['factory_id' => $factory->id, 'nama' => 'OVEN', 'created_at' => now(), 'updated_at' => now()]);
        $fqc = DB::table('departemen')->insertGetId(['factory_id' => $factory->id, 'nama' => 'FQC', 'created_at' => now(), 'updated_at' => now()]);
        $departments = [];
        foreach ([['QS', 'QS', 1, $oven], ['Oven', 'OVEN', 2, $oven], ['Bongkar', 'BONGKAR', 3, $oven], ['FQC', 'FQC', 4, $fqc]] as [$department, $code, $order, $parent]) {
            $sub = DB::table('sub_departemen')->insertGetId(['factory_id' => $factory->id, 'departemen_id' => $parent, 'nama' => $department, 'code' => $code, 'urutan' => $order, 'created_at' => now(), 'updated_at' => now()]);
            $departments[$code] = [$parent, $sub];
        }
        DB::table('factory_user')->where('factory_id', $factory->id)->where('user_id', $qc->id)->update(['departemen_id' => $oven]);
        DB::table('factory_user')->where('factory_id', $factory->id)->where('user_id', $spv->id)->update(['departemen_id' => $oven]);

        $sample = DB::table('samples')->insertGetId(['factory_id' => $factory->id, 'kode_sample' => 'DALU1-REGRESSION', 'diajukan_oleh' => 'QC', 'kepada' => 'QC', 'customer' => 'Test', 'model' => 'Model', 'spesifikasi' => 'Spec', 'created_at' => now(), 'updated_at' => now()]);
        $form = DB::table('formulirs')->insertGetId(['factory_id' => $factory->id, 'sampel_id' => $sample, 'size' => 'M', 'qty_sampel_kirim' => 1, 'running_ke' => 1, 'tanggal_permintaan' => now()->toDateString(), 'status' => 'Proses', 'created_at' => now(), 'updated_at' => now()]);
        $tasks = [];
        foreach (['QS', 'OVEN', 'BONGKAR', 'FQC'] as $code) {
            $tasks[$code] = DB::table('departemen_terlibat')->insertGetId(['factory_id' => $factory->id, 'formulir_id' => $form, 'sub_departemen_id' => $departments[$code][1], 'qty' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->actingAs($qc)->patch("/formulirs/{$form}/departemen/{$tasks['QS']}/paraf-qc")->assertStatus(409);
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $tasks['QS'], 'paraf_qc' => null]);

        DB::table('factory_user')->where('factory_id', $factory->id)->where('user_id', $spv->id)->update(['departemen_id' => $oven]);
        $this->actingAs($spv)->patch("/tugas-produksi/{$tasks['OVEN']}/terima")->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $tasks['OVEN'], 'tanggal_diterima' => null]);
        $this->actingAs($spv)->patch("/tugas-produksi/{$tasks['QS']}/terima")->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $tasks['QS'], 'diterima_oleh' => $spv->id]);
        $this->saveActual($spv, $tasks['QS'], $departments['QS'][1]);
        $this->actingAs($spv)->patch("/tugas-produksi/{$tasks['OVEN']}/terima")->assertRedirect()->assertSessionHas('success');
        $this->saveActual($spv, $tasks['OVEN'], $departments['OVEN'][1]);
        foreach (['QS', 'OVEN'] as $code) {
            $this->actingAs($qc)->patch("/formulirs/{$form}/departemen/{$tasks[$code]}/paraf-qc")->assertRedirect();
            $this->assertDatabaseHas('departemen_terlibat', ['id' => $tasks[$code], 'paraf_qc' => $qc->id]);
            $this->actingAs($spv)->patch("/formulirs/{$form}/departemen/{$tasks[$code]}/paraf-spv")->assertRedirect()->assertSessionHas('success');
        }
        $this->actingAs($spv)->patch("/tugas-produksi/{$tasks['BONGKAR']}/terima")->assertRedirect()->assertSessionHas('success');
        $this->saveActual($spv, $tasks['BONGKAR'], $departments['BONGKAR'][1]);
        DB::table('factory_user')->where('factory_id', $factory->id)->where('user_id', $spv->id)->update(['departemen_id' => $departments['FQC'][0]]);
        $this->actingAs($spv)->patch("/tugas-produksi/{$tasks['FQC']}/terima")->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $tasks['FQC'], 'tanggal_diterima' => null]);
        DB::table('factory_user')->where('factory_id', $factory->id)->where('user_id', $spv->id)->update(['departemen_id' => $oven]);
        $this->actingAs($qc)->patch("/formulirs/{$form}/departemen/{$tasks['BONGKAR']}/paraf-qc")->assertRedirect();
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $tasks['BONGKAR'], 'paraf_qc' => $qc->id]);
        $this->actingAs($spv)->patch("/formulirs/{$form}/departemen/{$tasks['BONGKAR']}/paraf-spv")->assertRedirect()->assertSessionHas('success');
        DB::table('factory_user')->where('factory_id', $factory->id)->where('user_id', $spv->id)->update(['departemen_id' => $departments['FQC'][0]]);
        $this->actingAs($spv)->patch("/tugas-produksi/{$tasks['FQC']}/terima")->assertRedirect()->assertSessionHas('success');
        $this->saveActual($spv, $tasks['FQC'], $departments['FQC'][1]);
        $this->actingAs($spv)->patch("/formulirs/{$form}/departemen/{$tasks['FQC']}/paraf-spv")->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $tasks['FQC'], 'paraf_spv' => null]);
        $this->actingAs($qc)->patch("/formulirs/{$form}/departemen/{$tasks['FQC']}/paraf-qc")->assertRedirect();
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $tasks['FQC'], 'paraf_qc' => $qc->id]);
        $this->actingAs($qc)->patch("/formulirs/{$form}/departemen/{$tasks['FQC']}/paraf-qc")->assertStatus(409);
        $this->actingAs($spv)->patch("/formulirs/{$form}/departemen/{$tasks['FQC']}/paraf-spv")->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $tasks['FQC'], 'paraf_spv' => $spv->id]);
        $this->actingAs($qcManager)->post("/persetujuan-manager/{$form}/paraf-pemeriksa")->assertRedirect()->assertSessionHas('success');
        $this->actingAs($qcManager)->post("/persetujuan-manager/{$form}/paraf-pemeriksa")->assertStatus(409);
        $this->actingAs($factoryManager)->post("/persetujuan-manager/{$form}/paraf-penyetuju")->assertRedirect();
        $this->actingAs($factoryManager)->post("/persetujuan-manager/{$form}/paraf-penyetuju")->assertStatus(409);
        $this->assertDatabaseHas('formulirs', ['id' => $form, 'status' => 'Selesai', 'diperiksa_oleh' => $qcManager->id, 'disetujui_oleh' => $factoryManager->id]);
        Http::assertNothingSent();
    }

    public function test_manager_approval_queue_only_lists_factories_assigned_to_manager(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $manager = $this->user('qc-manager-multi', 'QC Manager');
        $manager->factories()->attach([$first->id, $second->id]);
        $this->assign($first, $manager, 'qc_manager');

        foreach ([[$first, 'ASSIGNED'], [$second, 'UNASSIGNED']] as [$factory, $code]) {
            $sample = DB::table('samples')->insertGetId(['factory_id' => $factory->id, 'kode_sample' => $code, 'diajukan_oleh' => 'QC', 'kepada' => 'QC', 'customer' => 'Test', 'model' => 'Model', 'spesifikasi' => 'Spec', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('formulirs')->insert(['factory_id' => $factory->id, 'sampel_id' => $sample, 'size' => 'M', 'qty_sampel_kirim' => 1, 'running_ke' => 1, 'tanggal_permintaan' => now()->toDateString(), 'status' => 'Proses', 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->actingAs($manager)
            ->get('/persetujuan-manager')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('PersetujuanManager/Index')
                ->where('list_persetujuan.total', 1)
                ->where('list_persetujuan.data.0.sampel.kode_sample', 'ASSIGNED'));
    }

    public function test_manager_queue_respects_roles_assignments_and_admin_context(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $qcManager = $this->user('queue-qc', 'QC Manager');
        $factoryManager = $this->user('queue-factory', 'Factory Manager');
        $mixed = $this->user('queue-mixed', 'QC Manager');
        $mixed->assignRole('Factory Manager');
        $admin = $this->user('queue-admin', 'admin');
        foreach ([$qcManager, $factoryManager, $mixed] as $user) {
            $user->factories()->attach([$first->id, $second->id]);
        }
        $this->assign($first, $qcManager, 'qc_manager');
        $this->assign($second, $factoryManager, 'factory_manager');
        $this->assign($first, $mixed, 'qc_manager');
        $this->assign($second, $mixed, 'factory_manager');
        foreach ([[$first, 'FIRST'], [$second, 'SECOND']] as [$factory, $code]) {
            $sample = DB::table('samples')->insertGetId(['factory_id' => $factory->id, 'kode_sample' => $code, 'diajukan_oleh' => 'QC', 'kepada' => 'QC', 'customer' => 'Test', 'model' => 'Model', 'spesifikasi' => 'Spec', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('formulirs')->insert(['factory_id' => $factory->id, 'sampel_id' => $sample, 'size' => 'M', 'qty_sampel_kirim' => 1, 'running_ke' => 1, 'tanggal_permintaan' => now()->toDateString(), 'status' => 'Proses', 'created_at' => now(), 'updated_at' => now()]);
        }

        foreach ([[$qcManager, 'FIRST'], [$factoryManager, 'SECOND']] as [$user, $code]) {
            $this->actingAs($user)->get('/persetujuan-manager')->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('PersetujuanManager/Index')
                    ->where('list_persetujuan.total', 1)
                    ->where('list_persetujuan.data.0.sampel.kode_sample', $code));
        }
        $this->actingAs($mixed)->get('/persetujuan-manager')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('list_persetujuan.total', 2));
        $this->actingAs($mixed)->get('/persetujuan-manager?factory_id='.$first->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('list_persetujuan.total', 1)
                ->where('list_persetujuan.data.0.sampel.kode_sample', 'FIRST'));
        $this->actingAs($admin)->withSession(['factory_id' => $second->id])->get('/persetujuan-manager')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('list_persetujuan.total', 1)
                ->where('list_persetujuan.data.0.sampel.kode_sample', 'SECOND'));
    }

    public function test_cross_factory_production_mutations_and_admin_signing_are_forbidden(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $admin = $this->user('admin', 'admin');
        $qc = $this->user('foreign-qc', 'Quality Control');
        $localSpv = $this->user('local-spv', 'Supervisor');
        $localSpv->factories()->attach($first);
        $qc->factories()->attach($second);
        $this->assign($second, $qc, 'qc');
        $sample = DB::table('samples')->insertGetId(['factory_id' => $first->id, 'kode_sample' => 'PRIVATE', 'diajukan_oleh' => 'QC', 'kepada' => 'QC', 'customer' => 'Test', 'model' => 'Model', 'spesifikasi' => 'Spec', 'created_at' => now(), 'updated_at' => now()]);
        $form = DB::table('formulirs')->insertGetId(['factory_id' => $first->id, 'sampel_id' => $sample, 'size' => 'M', 'qty_sampel_kirim' => 1, 'running_ke' => 1, 'tanggal_permintaan' => now()->toDateString(), 'status' => 'Proses', 'created_at' => now(), 'updated_at' => now()]);
        $dept = DB::table('departemen')->insertGetId(['factory_id' => $first->id, 'nama' => 'QS', 'created_at' => now(), 'updated_at' => now()]);
        $sub = DB::table('sub_departemen')->insertGetId(['factory_id' => $first->id, 'departemen_id' => $dept, 'nama' => 'QS', 'code' => 'QS', 'urutan' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $otherDept = DB::table('departemen')->insertGetId(['factory_id' => $first->id, 'nama' => 'Oven', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('factory_user')->where('factory_id', $first->id)->where('user_id', $localSpv->id)->update(['departemen_id' => $otherDept]);
        $task = DB::table('departemen_terlibat')->insertGetId(['factory_id' => $first->id, 'formulir_id' => $form, 'sub_departemen_id' => $sub, 'qty' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('factory_user')->insert(['factory_id' => $first->id, 'user_id' => $admin->id, 'departemen_id' => $dept, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($qc)->patch("/tugas-produksi/{$task}/terima")->assertNotFound();
        $this->actingAs($localSpv)->patch("/tugas-produksi/{$task}/terima")->assertForbidden();
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $task, 'tanggal_diterima' => null]);
        $this->actingAs($admin)->withSession(['factory_id' => $first->id])->withHeader('X-Factory-Id', (string) $first->id)->patch("/formulirs/{$form}/departemen/{$task}/paraf-qc")->assertForbidden();
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $task, 'paraf_qc' => null, 'tanggal_diterima' => null]);
        $this->actingAs($qc)->withHeader('X-Factory-Id', (string) $second->id)->patch("/formulirs/{$form}/departemen/{$task}/paraf-qc")->assertNotFound();
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $task, 'paraf_qc' => null, 'tanggal_diterima' => null]);
        $this->assertDatabaseHas('formulirs', ['id' => $form, 'status' => 'Proses']);
    }

    private function saveActual(User $user, int $task, int $subDepartmentId): void
    {
        $response = $this->actingAs($user)->put("/tugas-produksi/{$task}", [
            'sub_departemen_id' => $subDepartmentId,
            'qty' => 1,
            'item_pemeriksaan' => [['nama' => 'Hasil uji', 'actual' => 'Lulus']],
        ]);
        $response->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $task, 'qty' => 1]);
        $items = json_decode(DB::table('departemen_terlibat')->where('id', $task)->value('item_pemeriksaan'), true);
        $this->assertSame('Lulus', $items[0]['actual']);
    }

    private function user(string $username, string $role): User
    {
        $user = User::factory()->create(['username' => $username, 'email' => $username.'@example.test', 'whatsapp' => '62800000000']);
        $user->assignRole($role);

        return $user;
    }

    private function assign(Factory $factory, User $user, string $responsibility): void
    {
        FactoryAssignment::create(['factory_id' => $factory->id, 'user_id' => $user->id, 'responsibility' => $responsibility]);
    }
}

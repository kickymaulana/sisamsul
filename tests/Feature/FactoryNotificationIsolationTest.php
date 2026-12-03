<?php

namespace Tests\Feature;

use App\Models\Factory;
use App\Models\FactoryAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FactoryNotificationIsolationTest extends TestCase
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
        foreach (['Quality Control', 'Supervisor', 'QC Manager', 'Factory Manager'] as $role) {
            Role::create(['name' => $role]);
        }
    }

    public function test_non_fqc_spv_notifies_both_factory_qc_assignees_only(): void
    {
        $factory = Factory::where('code', 'DALU1')->firstOrFail();
        $foreignFactory = Factory::where('code', 'DALU2')->firstOrFail();
        $department = $this->department($factory, 'PRODUKSI');
        $subDepartment = $this->subDepartment($factory, $department, 'QS', 1);
        $spv = $this->user('Supervisor Produksi', 'spv-produksi', 'Supervisor', $factory, $department);
        $sarah = $this->assignedUser('Sarah', 'sarah-qc', 'Quality Control', $factory, 'qc');
        $zuki = $this->assignedUser('Zuki', 'zuki-qc', 'Quality Control', $factory, 'qc');
        $foreignQc = $this->assignedUser('QC Asing', 'qc-asing', 'Quality Control', $foreignFactory, 'qc');
        [$form, $task] = $this->workflow($factory, $subDepartment, 'NOTIF-SPV-QC', [
            'tanggal_diterima' => now(),
            'diterima_oleh' => $spv->id,
        ]);

        $this->actingAs($spv)
            ->patch("/formulirs/{$form}/departemen/{$task}/paraf-spv")
            ->assertRedirect()
            ->assertSessionHas('success');

        $url = route('formulirs.departemen.edit', ['formulir' => $form, 'departemen_terlibat' => $task]);
        $message = '[DALU1] Sampel baru NOTIF-SPV-QC Customer Model M run: 1 siap untuk diparaf qc oleh QC di QS';
        $this->assertNotification($sarah, $factory, $message, $url);
        $this->assertNotification($zuki, $factory, $message, $url);
        $this->assertNoNotification($foreignQc);
        Http::assertNothingSent();
    }

    public function test_fqc_qc_notifies_assigned_fqc_supervisors_only(): void
    {
        $factory = Factory::where('code', 'DALU1')->firstOrFail();
        $foreignFactory = Factory::where('code', 'DALU2')->firstOrFail();
        $department = $this->department($factory, 'FQC');
        $subDepartment = $this->subDepartment($factory, $department, 'FQC', 1);
        $qc = $this->assignedUser('QC Lokal', 'qc-lokal', 'Quality Control', $factory, 'qc');
        $firstSupervisor = $this->assignedUser('FQC Supervisor 1', 'fqc-spv-1', 'Supervisor', $factory, 'fqc_spv', $department);
        $secondSupervisor = $this->assignedUser('FQC Supervisor 2', 'fqc-spv-2', 'Supervisor', $factory, 'fqc_spv', $department);
        $foreignSupervisor = $this->assignedUser('FQC Supervisor Asing', 'fqc-spv-asing', 'Supervisor', $foreignFactory, 'fqc_spv');
        [$form, $task] = $this->workflow($factory, $subDepartment, 'NOTIF-QC-FQC', [
            'tanggal_diterima' => now(),
            'diterima_oleh' => $firstSupervisor->id,
        ]);

        $this->actingAs($qc)
            ->patch("/formulirs/{$form}/departemen/{$task}/paraf-qc")
            ->assertRedirect()
            ->assertSessionHas('success');

        $url = route('tugas.produksi.edit', ['departemen_terlibat' => $task]);
        $message = '[DALU1] Sampel NOTIF-QC-FQC Customer Model M run: 1 sudah diparafQC FQC';
        $this->assertNotification($firstSupervisor, $factory, $message, $url);
        $this->assertNotification($secondSupervisor, $factory, $message, $url);
        $this->assertNoNotification($foreignSupervisor);
        Http::assertNothingSent();
    }

    public function test_fqc_spv_notifies_assigned_qc_managers_only(): void
    {
        $factory = Factory::where('code', 'DALU1')->firstOrFail();
        $foreignFactory = Factory::where('code', 'DALU2')->firstOrFail();
        $department = $this->department($factory, 'FQC');
        $subDepartment = $this->subDepartment($factory, $department, 'FQC', 1);
        $qc = $this->assignedUser('QC Lokal', 'qc-fqc', 'Quality Control', $factory, 'qc');
        $spv = $this->assignedUser('FQC Supervisor', 'fqc-spv', 'Supervisor', $factory, 'fqc_spv', $department);
        $firstManager = $this->assignedUser('QC Manager 1', 'qc-manager-1', 'QC Manager', $factory, 'qc_manager');
        $secondManager = $this->assignedUser('QC Manager 2', 'qc-manager-2', 'QC Manager', $factory, 'qc_manager');
        $foreignManager = $this->assignedUser('QC Manager Asing', 'qc-manager-asing', 'QC Manager', $foreignFactory, 'qc_manager');
        [$form, $task] = $this->workflow($factory, $subDepartment, 'NOTIF-FQC-MANAGER', [
            'tanggal_diterima' => now(),
            'diterima_oleh' => $spv->id,
            'paraf_qc' => $qc->id,
        ]);

        $this->actingAs($spv)
            ->patch("/formulirs/{$form}/departemen/{$task}/paraf-spv")
            ->assertRedirect()
            ->assertSessionHas('success');

        $url = route('persetujuan.manager.show', ['formulir' => $form]);
        $message = '[DALU1] Sampel baru NOTIF-FQC-MANAGER Customer Model M run: 1 siap untuk disetujui oleh QC Manager di FQC';
        $this->assertNotification($firstManager, $factory, $message, $url);
        $this->assertNotification($secondManager, $factory, $message, $url);
        $this->assertNoNotification($foreignManager);
        Http::assertNothingSent();
    }

    public function test_qc_manager_notifies_assigned_factory_managers_only(): void
    {
        $factory = Factory::where('code', 'DALU1')->firstOrFail();
        $foreignFactory = Factory::where('code', 'DALU2')->firstOrFail();
        $department = $this->department($factory, 'FQC');
        $subDepartment = $this->subDepartment($factory, $department, 'FQC', 1);
        $qc = $this->assignedUser('QC Lokal', 'qc-final', 'Quality Control', $factory, 'qc');
        $spv = $this->assignedUser('FQC Supervisor', 'fqc-spv-final', 'Supervisor', $factory, 'fqc_spv', $department);
        $qcManager = $this->assignedUser('QC Manager', 'qc-manager-final', 'QC Manager', $factory, 'qc_manager');
        $firstFactoryManager = $this->assignedUser('Factory Manager 1', 'factory-manager-1', 'Factory Manager', $factory, 'factory_manager');
        $secondFactoryManager = $this->assignedUser('Factory Manager 2', 'factory-manager-2', 'Factory Manager', $factory, 'factory_manager');
        $foreignFactoryManager = $this->assignedUser('Factory Manager Asing', 'factory-manager-asing', 'Factory Manager', $foreignFactory, 'factory_manager');
        [$form] = $this->workflow($factory, $subDepartment, 'NOTIF-MANAGER-FACTORY', [
            'tanggal_diterima' => now(),
            'diterima_oleh' => $spv->id,
            'tanggal_selesai' => now(),
            'paraf_qc' => $qc->id,
            'paraf_spv' => $spv->id,
        ]);

        $this->actingAs($qcManager)
            ->post("/persetujuan-manager/{$form}/paraf-pemeriksa")
            ->assertRedirect()
            ->assertSessionHas('success');

        $url = route('persetujuan.manager.show', ['formulir' => $form]);
        $message = '[DALU1] Sampel baru NOTIF-MANAGER-FACTORY Customer Model M run: 1 siap untuk disetujui';
        $this->assertNotification($firstFactoryManager, $factory, $message, $url);
        $this->assertNotification($secondFactoryManager, $factory, $message, $url);
        $this->assertNoNotification($foreignFactoryManager);
        Http::assertNothingSent();
    }

    private function user(string $name, string $username, string $role, Factory $factory, ?int $department = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'username' => $username,
            'email' => $username.'@example.test',
            'whatsapp' => '62800000000',
        ]);
        $user->assignRole($role);
        $user->factories()->attach($factory->id, ['departemen_id' => $department]);

        return $user;
    }

    private function assignedUser(string $name, string $username, string $role, Factory $factory, string $responsibility, ?int $department = null): User
    {
        $user = $this->user($name, $username, $role, $factory, $department);
        FactoryAssignment::create([
            'factory_id' => $factory->id,
            'user_id' => $user->id,
            'responsibility' => $responsibility,
        ]);

        return $user;
    }

    private function department(Factory $factory, string $name): int
    {
        return DB::table('departemen')->insertGetId([
            'factory_id' => $factory->id,
            'nama' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function subDepartment(Factory $factory, int $department, string $code, int $order): int
    {
        return DB::table('sub_departemen')->insertGetId([
            'factory_id' => $factory->id,
            'departemen_id' => $department,
            'nama' => $code,
            'code' => $code,
            'urutan' => $order,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function workflow(Factory $factory, int $subDepartment, string $sampleCode, array $taskAttributes): array
    {
        $sample = DB::table('samples')->insertGetId([
            'factory_id' => $factory->id,
            'kode_sample' => $sampleCode,
            'diajukan_oleh' => 'QC',
            'kepada' => 'QC',
            'customer' => 'Customer',
            'model' => 'Model',
            'spesifikasi' => 'Spec',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $form = DB::table('formulirs')->insertGetId([
            'factory_id' => $factory->id,
            'sampel_id' => $sample,
            'size' => 'M',
            'qty_sampel_kirim' => 1,
            'running_ke' => 1,
            'tanggal_permintaan' => now()->toDateString(),
            'status' => 'Proses',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $task = DB::table('departemen_terlibat')->insertGetId(array_merge([
            'factory_id' => $factory->id,
            'formulir_id' => $form,
            'sub_departemen_id' => $subDepartment,
            'qty' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $taskAttributes));

        return [$form, $task];
    }

    private function assertNotification(User $user, Factory $factory, string $message, string $url): void
    {
        $this->assertCount(1, $user->notifications);
        $this->assertSame([
            'factory_id' => $factory->id,
            'pesan' => $message,
            'url' => $url,
        ], $user->notifications->first()->data);
    }

    private function assertNoNotification(User $user): void
    {
        $this->assertCount(0, $user->notifications);
    }
}

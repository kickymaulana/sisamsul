<?php

namespace Tests\Feature;

use App\Models\Factory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SharedMasterPolicyTest extends TestCase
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
        Role::create(['name' => 'admin']);
        Role::create(['name' => 'Quality Control']);
    }

    public function test_qc_cannot_update_or_delete_shared_master_data_and_actions_are_hidden(): void
    {
        [$first] = $this->factories();
        $qc = $this->userWithRole('shared-policy-qc', 'Quality Control', $first->id);
        [$department, $subDepartment] = $this->sharedMaster();

        $this->actingAs($qc);

        $this->get('/master/departemens/'.$department)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('departemen.can_manage', false));
        $this->get('/master/sub-departemens/'.$subDepartment)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('sub.can_manage', false));
        Http::fake();
        $this->get('/master/departemens/'.$department.'/edit')->assertForbidden();
        $this->put('/master/departemens/'.$department, ['nama' => 'SHARED CHANGED'])->assertForbidden();
        $this->delete('/master/departemens/'.$department)->assertForbidden();
        $this->get('/master/sub-departemens/'.$subDepartment.'/edit')->assertForbidden();
        $this->put('/master/sub-departemens/'.$subDepartment, [
            'departemen_id' => $department,
            'nama' => 'SHARED SUB CHANGED',
            'urutan' => 2,
        ])->assertForbidden();
        $this->delete('/master/sub-departemens/'.$subDepartment)->assertForbidden();

        $this->assertDatabaseHas('departemen', ['id' => $department, 'nama' => 'SHARED DEPARTMENT']);
        $this->assertDatabaseHas('sub_departemen', ['id' => $subDepartment, 'nama' => 'SHARED SUB']);
        Http::assertNothingSent();
    }

    public function test_admin_can_update_shared_department_and_subdepartment_with_current_context(): void
    {
        [$first] = $this->factories();
        $admin = $this->userWithRole('shared-policy-admin', 'admin');
        [$department, $subDepartment] = $this->sharedMaster();
        $headers = ['X-Factory-Id' => (string) $first->id];

        $this->actingAs($admin)->withSession(['factory_id' => $first->id]);
        $this->put('/master/departemens/'.$department, ['nama' => 'SHARED DEPARTMENT UPDATED'], $headers)
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->put('/master/sub-departemens/'.$subDepartment, [
            'departemen_id' => $department,
            'nama' => 'SHARED SUB UPDATED',
            'urutan' => 2,
        ], $headers)->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('departemen', ['id' => $department, 'factory_id' => null, 'nama' => 'SHARED DEPARTMENT UPDATED']);
        $this->assertDatabaseHas('sub_departemen', ['id' => $subDepartment, 'factory_id' => null, 'departemen_id' => $department, 'nama' => 'SHARED SUB UPDATED']);
        Http::assertNothingSent();
    }

    public function test_used_shared_department_cannot_be_deleted_when_only_other_factory_references_it(): void
    {
        [$first, $second] = $this->factories();
        $admin = $this->userWithRole('used-shared-department-admin', 'admin');
        $department = $this->insertDepartment(null, 'USED SHARED DEPARTMENT');
        $otherFactoryUser = User::factory()->create(['username' => 'other-factory-department-user', 'whatsapp' => '62810000101']);
        $otherFactoryUser->factories()->attach($second->id, ['departemen_id' => $department]);

        $this->actingAs($admin)->withSession(['factory_id' => $first->id])
            ->delete('/master/departemens/'.$department, [], ['X-Factory-Id' => (string) $first->id])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('departemen', ['id' => $department]);
        Http::assertNothingSent();
    }

    public function test_used_shared_subdepartment_cannot_be_deleted_when_only_other_factory_references_it(): void
    {
        [$first, $second] = $this->factories();
        $admin = $this->userWithRole('used-shared-sub-admin', 'admin');
        [$department, $subDepartment] = $this->sharedMaster('USED SHARED PARENT', 'USED SHARED SUB');
        $this->insertTask($second->id, $subDepartment);

        $this->actingAs($admin)->withSession(['factory_id' => $first->id])
            ->delete('/master/sub-departemens/'.$subDepartment, [], ['X-Factory-Id' => (string) $first->id])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('departemen', ['id' => $department]);
        $this->assertDatabaseHas('sub_departemen', ['id' => $subDepartment]);
        Http::assertNothingSent();
    }

    public function test_admin_can_delete_unused_shared_master_data_with_current_context(): void
    {
        [$first] = $this->factories();
        $admin = $this->userWithRole('unused-shared-admin', 'admin');
        [$department, $subDepartment] = $this->sharedMaster('UNUSED SHARED DEPARTMENT', 'UNUSED SHARED SUB');
        $headers = ['X-Factory-Id' => (string) $first->id];

        $this->actingAs($admin)->withSession(['factory_id' => $first->id]);
        $this->delete('/master/sub-departemens/'.$subDepartment, [], $headers)->assertRedirect()->assertSessionHas('success');
        $this->delete('/master/departemens/'.$department, [], $headers)->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseMissing('sub_departemen', ['id' => $subDepartment]);
        $this->assertDatabaseMissing('departemen', ['id' => $department]);
        Http::assertNothingSent();
    }

    public function test_qc_preserves_normal_crud_for_own_factory_master_data(): void
    {
        [$first] = $this->factories();
        $qc = $this->userWithRole('own-factory-qc', 'Quality Control', $first->id);

        $this->actingAs($qc);
        $this->post('/master/departemens/create', ['nama' => 'OWN DEPARTMENT'])->assertRedirect()->assertSessionHas('success');
        $department = (int) DB::table('departemen')->where('nama', 'OWN DEPARTMENT')->value('id');
        $this->post('/master/sub-departemens/create', [
            'departemen_id' => $department,
            'nama' => 'OWN SUB',
            'urutan' => 1,
        ])->assertRedirect()->assertSessionHas('success');
        $subDepartment = (int) DB::table('sub_departemen')->where('nama', 'OWN SUB')->value('id');

        $this->put('/master/departemens/'.$department, ['nama' => 'OWN DEPARTMENT UPDATED'])->assertRedirect()->assertSessionHas('success');
        $this->put('/master/sub-departemens/'.$subDepartment, [
            'departemen_id' => $department,
            'nama' => 'OWN SUB UPDATED',
            'urutan' => 2,
        ])->assertRedirect()->assertSessionHas('success');
        $this->delete('/master/sub-departemens/'.$subDepartment)->assertRedirect()->assertSessionHas('success');
        $this->delete('/master/departemens/'.$department)->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseMissing('sub_departemen', ['id' => $subDepartment]);
        $this->assertDatabaseMissing('departemen', ['id' => $department]);
        Http::assertNothingSent();
    }

    public function test_subdepartment_cannot_be_reparented_between_shared_and_local_departments(): void
    {
        [$first] = $this->factories();
        $admin = $this->userWithRole('reparent-policy-admin', 'admin');
        [$sharedDepartment, $sharedSubDepartment] = $this->sharedMaster('REPARENT SHARED', 'REPARENT SHARED SUB');
        $localDepartment = $this->insertDepartment($first->id, 'REPARENT LOCAL');
        $localSubDepartment = $this->insertSubDepartment($first->id, $localDepartment, 'REPARENT LOCAL SUB');
        $headers = ['X-Factory-Id' => (string) $first->id];

        $this->actingAs($admin)->withSession(['factory_id' => $first->id]);
        $this->from('/master/sub-departemens/'.$sharedSubDepartment.'/edit')->put('/master/sub-departemens/'.$sharedSubDepartment, [
            'departemen_id' => $localDepartment,
            'nama' => 'REPARENT SHARED SUB',
            'urutan' => 1,
        ], $headers)->assertRedirect()->assertSessionHasErrors('factory_id');
        $this->from('/master/sub-departemens/'.$localSubDepartment.'/edit')->put('/master/sub-departemens/'.$localSubDepartment, [
            'departemen_id' => $sharedDepartment,
            'nama' => 'REPARENT LOCAL SUB',
            'urutan' => 1,
        ], $headers)->assertRedirect()->assertSessionHasErrors('factory_id');

        $this->assertDatabaseHas('sub_departemen', ['id' => $sharedSubDepartment, 'factory_id' => null, 'departemen_id' => $sharedDepartment]);
        $this->assertDatabaseHas('sub_departemen', ['id' => $localSubDepartment, 'factory_id' => $first->id, 'departemen_id' => $localDepartment]);
        Http::assertNothingSent();
    }

    public function test_admin_master_mutations_reject_stale_or_missing_factory_headers_without_changes(): void
    {
        [$first, $second] = $this->factories();
        $admin = $this->userWithRole('stale-master-admin', 'admin');
        [$department, $subDepartment] = $this->sharedMaster('STALE SHARED DEPARTMENT', 'STALE SHARED SUB');

        $this->actingAs($admin)->withSession(['factory_id' => $second->id]);
        foreach ([['X-Factory-Id' => (string) $first->id], []] as $headers) {
            $this->put('/master/departemens/'.$department, ['nama' => 'STALE CHANGED'], $headers)->assertStatus(409);
            $this->delete('/master/departemens/'.$department, [], $headers)->assertStatus(409);
            $this->put('/master/sub-departemens/'.$subDepartment, [
                'departemen_id' => $department,
                'nama' => 'STALE SUB CHANGED',
                'urutan' => 2,
            ], $headers)->assertStatus(409);
            $this->delete('/master/sub-departemens/'.$subDepartment, [], $headers)->assertStatus(409);
        }

        $this->assertDatabaseHas('departemen', ['id' => $department, 'nama' => 'STALE SHARED DEPARTMENT']);
        $this->assertDatabaseHas('sub_departemen', ['id' => $subDepartment, 'nama' => 'STALE SHARED SUB', 'urutan' => 1]);
        Http::assertNothingSent();
    }

    private function factories(): array
    {
        return [
            Factory::where('code', 'DALU1')->firstOrFail(),
            Factory::where('code', 'DALU2')->firstOrFail(),
        ];
    }

    private function userWithRole(string $username, string $role, ?int $factoryId = null): User
    {
        $user = User::factory()->create(['username' => $username, 'whatsapp' => fake()->unique()->numerify('628#########')]);
        $user->assignRole($role);
        if ($factoryId !== null) {
            $user->factories()->attach($factoryId);
        }

        return $user;
    }

    private function sharedMaster(string $departmentName = 'SHARED DEPARTMENT', string $subDepartmentName = 'SHARED SUB'): array
    {
        $department = $this->insertDepartment(null, $departmentName);

        return [$department, $this->insertSubDepartment(null, $department, $subDepartmentName)];
    }

    private function insertDepartment(?int $factoryId, string $name): int
    {
        return DB::table('departemen')->insertGetId([
            'factory_id' => $factoryId,
            'nama' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertSubDepartment(?int $factoryId, int $departmentId, string $name): int
    {
        return DB::table('sub_departemen')->insertGetId([
            'factory_id' => $factoryId,
            'departemen_id' => $departmentId,
            'code' => str_replace(' ', '_', $name),
            'nama' => $name,
            'urutan' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertTask(int $factoryId, int $subDepartmentId): void
    {
        $sample = DB::table('samples')->insertGetId([
            'factory_id' => $factoryId,
            'kode_sample' => 'SHARED-POLICY-'.fake()->unique()->numerify('####'),
            'diajukan_oleh' => 'QC',
            'kepada' => 'QC',
            'customer' => 'Test',
            'model' => 'Test',
            'spesifikasi' => 'Test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $form = DB::table('formulirs')->insertGetId([
            'factory_id' => $factoryId,
            'sampel_id' => $sample,
            'size' => 'M',
            'qty_sampel_kirim' => 1,
            'running_ke' => 1,
            'tanggal_permintaan' => now()->toDateString(),
            'status' => 'Draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('departemen_terlibat')->insert([
            'factory_id' => $factoryId,
            'formulir_id' => $form,
            'sub_departemen_id' => $subDepartmentId,
            'qty' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

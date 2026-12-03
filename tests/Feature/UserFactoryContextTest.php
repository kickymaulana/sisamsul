<?php

namespace Tests\Feature;

use App\Models\Factory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserFactoryContextTest extends TestCase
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

    public function test_department_index_and_detail_are_isolated_by_selected_factory_and_membership(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $admin = User::factory()->create(['username' => 'department-admin', 'whatsapp' => '62810000001']);
        $admin->assignRole('admin');
        $firstDepartment = DB::table('departemen')->insertGetId(['nama' => 'Produksi DALU1', 'factory_id' => $first->id, 'created_at' => now(), 'updated_at' => now()]);
        $secondDepartment = DB::table('departemen')->insertGetId(['nama' => 'Produksi DALU2', 'factory_id' => $second->id, 'created_at' => now(), 'updated_at' => now()]);
        $firstOnly = User::factory()->create(['username' => 'first-only', 'whatsapp' => '62810000002', 'departemen_id' => $secondDepartment]);
        $secondOnly = User::factory()->create(['username' => 'second-only', 'whatsapp' => '62810000003', 'departemen_id' => $firstDepartment]);
        $shared = User::factory()->create(['username' => 'shared-person', 'whatsapp' => '62810000004', 'departemen_id' => $secondDepartment]);
        DB::table('factory_user')->insert([
            ['factory_id' => $first->id, 'user_id' => $firstOnly->id, 'departemen_id' => $firstDepartment],
            ['factory_id' => $second->id, 'user_id' => $secondOnly->id, 'departemen_id' => $secondDepartment],
            ['factory_id' => $first->id, 'user_id' => $shared->id, 'departemen_id' => $firstDepartment],
            ['factory_id' => $second->id, 'user_id' => $shared->id, 'departemen_id' => $secondDepartment],
        ]);

        $this->actingAs($admin)->withSession(['factory_id' => $first->id]);
        $this->get('/master/departemens')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Master/Departemen/Index')
                ->where('list_departemen.data', fn ($departments) => collect($departments)->pluck('id')->all() === [$firstDepartment] && collect($departments)->first()['users_count'] === 2));
        $this->get('/master/departemens/'.$firstDepartment)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Master/Departemen/Show')
                ->where('departemen.users', fn ($users) => collect($users)->pluck('username')->sort()->values()->all() === ['first-only', 'shared-person']));

        $this->withSession(['factory_id' => $second->id]);
        $this->get('/master/departemens')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('list_departemen.data', fn ($departments) => collect($departments)->pluck('id')->all() === [$secondDepartment] && collect($departments)->first()['users_count'] === 2));
        $this->get('/master/departemens/'.$secondDepartment)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('departemen.users', fn ($users) => collect($users)->pluck('username')->sort()->values()->all() === ['second-only', 'shared-person']));
    }

    public function test_admin_mutations_reject_stale_or_missing_context_and_allow_current_context(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $admin = User::factory()->create(['username' => 'admin-test', 'whatsapp' => '62811111111']);
        $admin->assignRole('admin');
        $target = User::factory()->create(['username' => 'target-test', 'whatsapp' => '62822222222']);
        $target->factories()->attach($second);
        $department = DB::table('departemen')->insertGetId(['nama' => 'Test', 'factory_id' => $second->id]);
        $data = ['name' => 'Created', 'username' => 'created-test', 'whatsapp' => '62833333333', 'email' => 'created@example.test', 'departemen_id' => $department, 'password' => 'password123', 'password_confirmation' => 'password123'];
        $update = ['name' => 'Changed', 'username' => 'target-test', 'whatsapp' => '62822222222', 'email' => $target->email, 'departemen_id' => $department];
        $this->actingAs($admin)->withSession(['factory_id' => $second->id]);

        foreach ([(string) $first->id, null] as $context) {
            $headers = $context === null ? [] : ['X-Factory-Id' => $context];
            $this->post('/master/users/create', $data, $headers)->assertStatus(409);
            $this->put('/master/users/'.$target->id, $update, $headers)->assertStatus(409);
            $this->delete('/master/users/'.$target->id, [], $headers)->assertStatus(409);
            $this->assertDatabaseMissing('users', ['username' => 'created-test']);
            $this->assertDatabaseHas('users', ['id' => $target->id, 'name' => $target->name]);
            $this->assertDatabaseHas('factory_user', ['user_id' => $target->id, 'factory_id' => $second->id, 'departemen_id' => null]);
        }

        $headers = ['X-Factory-Id' => (string) $second->id];
        $this->post('/master/users/create', $data, $headers)->assertRedirect();
        $this->assertDatabaseHas('users', ['username' => 'created-test']);
        $this->put('/master/users/'.$target->id, $update, $headers)->assertRedirect();
        $this->assertDatabaseHas('users', ['id' => $target->id, 'name' => 'Changed']);
        $this->assertDatabaseHas('factory_user', ['user_id' => $target->id, 'factory_id' => $second->id, 'departemen_id' => $department]);
        $this->delete('/master/users/'.$target->id, [], $headers)->assertRedirect();
        $this->assertDatabaseHas('users', ['id' => $target->id]);
        $this->assertDatabaseMissing('factory_user', ['user_id' => $target->id, 'factory_id' => $second->id]);
        Http::assertNothingSent();
    }

    public function test_factory_configuration_update_rejects_stale_context_without_changes_and_accepts_current_context(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $admin = User::factory()->create(['username' => 'factory-admin', 'whatsapp' => '62866666666']);
        $admin->assignRole('admin');
        $original = User::factory()->create(['username' => 'factory-original', 'whatsapp' => '62877777777']);
        $replacement = User::factory()->create(['username' => 'factory-replacement', 'whatsapp' => '62888888888']);
        $original->assignRole('Quality Control');
        $replacement->assignRole('Quality Control');
        $original->factories()->attach($second);
        $original->factoryAssignments()->create(['factory_id' => $second->id, 'responsibility' => 'qc']);
        $data = [
            'members' => [['user_id' => $replacement->id, 'departemen_id' => null]],
            'assignments' => [['user_id' => $replacement->id, 'responsibility' => 'qc']],
        ];

        $this->actingAs($admin)->withSession(['factory_id' => $second->id]);
        $this->put('/master/factories/'.$second->id, $data, ['X-Factory-Id' => (string) $first->id])->assertStatus(409);
        $this->assertDatabaseHas('factory_user', ['factory_id' => $second->id, 'user_id' => $original->id]);
        $this->assertDatabaseMissing('factory_user', ['factory_id' => $second->id, 'user_id' => $replacement->id]);
        $this->assertDatabaseHas('factory_assignments', ['factory_id' => $second->id, 'user_id' => $original->id, 'responsibility' => 'qc']);
        $this->assertDatabaseMissing('factory_assignments', ['factory_id' => $second->id, 'user_id' => $replacement->id]);

        $this->put('/master/factories/'.$first->id, $data, ['X-Factory-Id' => (string) $first->id])->assertForbidden();
        $this->assertDatabaseMissing('factory_user', ['factory_id' => $first->id, 'user_id' => $replacement->id]);
        $this->assertDatabaseMissing('factory_assignments', ['factory_id' => $first->id, 'user_id' => $replacement->id]);

        $this->put('/master/factories/'.$second->id, $data, ['X-Factory-Id' => (string) $second->id])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('factory_user', ['factory_id' => $second->id, 'user_id' => $original->id]);
        $this->assertDatabaseHas('factory_user', ['factory_id' => $second->id, 'user_id' => $replacement->id]);
        $this->assertDatabaseMissing('factory_assignments', ['factory_id' => $second->id, 'user_id' => $original->id, 'responsibility' => 'qc']);
        $this->assertDatabaseHas('factory_assignments', ['factory_id' => $second->id, 'user_id' => $replacement->id, 'responsibility' => 'qc']);
        Http::assertNothingSent();
    }

    public function test_admin_removes_only_selected_factory_access_and_preserves_signatures(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $admin = User::factory()->create(['username' => fake()->unique()->userName(), 'whatsapp' => fake()->unique()->numerify('628#########')]);
        $admin->assignRole('admin');
        $target = User::factory()->create(['username' => fake()->unique()->userName(), 'whatsapp' => fake()->unique()->numerify('628#########')]);
        $target->assignRole('Quality Control');
        $target->factories()->attach([$first->id, $second->id]);
        foreach ([$first, $second] as $factory) {
            $target->factoryAssignments()->create(['factory_id' => $factory->id, 'responsibility' => 'qc']);
        }
        $department = DB::table('departemen')->insertGetId(['nama' => 'Test', 'factory_id' => $first->id]);
        $subDepartment = DB::table('sub_departemen')->insertGetId(['departemen_id' => $department, 'nama' => 'Test', 'urutan' => 1]);
        $sample = DB::table('samples')->insertGetId(['factory_id' => $first->id, 'kode_sample' => 'SIGN', 'diajukan_oleh' => 'QC', 'kepada' => 'QC', 'customer' => 'Test', 'model' => 'Test', 'spesifikasi' => 'Test']);
        $form = DB::table('formulirs')->insertGetId(['factory_id' => $first->id, 'sampel_id' => $sample, 'size' => 'M', 'qty_sampel_kirim' => 1, 'running_ke' => 1, 'tanggal_permintaan' => now()->toDateString(), 'status' => 'Proses']);
        $task = DB::table('departemen_terlibat')->insertGetId(['factory_id' => $first->id, 'formulir_id' => $form, 'sub_departemen_id' => $subDepartment, 'qty' => 1, 'paraf_qc' => $target->id, 'paraf_spv' => $target->id, 'diterima_oleh' => $target->id]);

        $this->actingAs($admin)->withSession(['factory_id' => $first->id])
            ->delete('/master/users/'.$target->id, [], ['X-Factory-Id' => (string) $first->id])
            ->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('users', ['id' => $target->id]);
        $this->assertTrue($target->fresh()->hasRole('Quality Control'));
        $this->assertDatabaseMissing('factory_user', ['user_id' => $target->id, 'factory_id' => $first->id]);
        $this->assertDatabaseHas('factory_user', ['user_id' => $target->id, 'factory_id' => $second->id]);
        $this->assertDatabaseMissing('factory_assignments', ['user_id' => $target->id, 'factory_id' => $first->id]);
        $this->assertDatabaseHas('factory_assignments', ['user_id' => $target->id, 'factory_id' => $second->id, 'responsibility' => 'qc']);
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $task, 'paraf_qc' => $target->id, 'paraf_spv' => $target->id, 'diterima_oleh' => $target->id]);
        Http::assertNothingSent();
    }

    public function test_removal_authorization_and_self_removal_protection(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $qc = User::factory()->create(['username' => fake()->unique()->userName(), 'whatsapp' => fake()->unique()->numerify('628#########')]);
        $qc->assignRole('Quality Control');
        $qc->factories()->attach($first);
        $target = User::factory()->create(['username' => fake()->unique()->userName(), 'whatsapp' => fake()->unique()->numerify('628#########')]);
        $target->factories()->attach([$first->id, $second->id]);
        $foreign = User::factory()->create(['username' => fake()->unique()->userName(), 'whatsapp' => fake()->unique()->numerify('628#########')]);
        $foreign->factories()->attach($second);
        $admin = User::factory()->create(['username' => fake()->unique()->userName(), 'whatsapp' => fake()->unique()->numerify('628#########')]);
        $admin->assignRole('admin');
        $admin->factories()->attach($first);

        $this->actingAs($qc)->delete('/master/users/'.$target->id)->assertForbidden();
        $this->delete('/master/users/'.$foreign->id)->assertNotFound();
        $this->delete('/master/users/'.$admin->id)->assertForbidden();
        $this->delete('/master/users/'.$qc->id)->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseHas('factory_user', ['user_id' => $target->id, 'factory_id' => $first->id]);
        $this->assertDatabaseHas('factory_user', ['user_id' => $qc->id, 'factory_id' => $first->id]);
        $this->assertDatabaseHas('factory_user', ['user_id' => $admin->id, 'factory_id' => $first->id]);
        Http::assertNothingSent();
    }

    public function test_non_admin_can_delete_single_factory_user_without_context_header(): void
    {
        $factory = Factory::where('code', 'DALU1')->firstOrFail();
        $qc = User::factory()->create(['username' => 'qc-test', 'whatsapp' => '62844444444']);
        $qc->assignRole('Quality Control');
        $qc->factories()->attach($factory);
        $target = User::factory()->create(['username' => 'qc-target', 'whatsapp' => '62855555555']);
        $target->factories()->attach($factory);
        $this->actingAs($qc)->delete('/master/users/'.$target->id)->assertRedirect();
        $this->assertDatabaseHas('users', ['id' => $target->id]);
        $this->assertDatabaseMissing('factory_user', ['user_id' => $target->id, 'factory_id' => $factory->id]);
        Http::assertNothingSent();
    }

    public function test_master_direct_foreign_ids_are_hidden_for_user_department_and_subdepartment_routes(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $qc = User::factory()->create(['username' => 'master-route-qc', 'whatsapp' => '62812345670']);
        $qc->assignRole('Quality Control');
        $qc->factories()->attach($first);
        $foreignUser = User::factory()->create(['username' => 'master-route-foreign', 'whatsapp' => '62812345671']);
        $foreignUser->factories()->attach($second);
        $foreignDepartment = DB::table('departemen')->insertGetId(['factory_id' => $second->id, 'nama' => 'MASTER FOREIGN', 'created_at' => now(), 'updated_at' => now()]);
        $foreignSubDepartment = DB::table('sub_departemen')->insertGetId(['factory_id' => $second->id, 'departemen_id' => $foreignDepartment, 'code' => 'MASTER_FOREIGN', 'nama' => 'MASTER FOREIGN', 'urutan' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($qc);

        foreach ([
            '/master/users/'.$foreignUser->id,
            '/master/users/'.$foreignUser->id.'/edit',
            '/master/departemens/'.$foreignDepartment,
            '/master/departemens/'.$foreignDepartment.'/edit',
            '/master/sub-departemens/'.$foreignSubDepartment,
            '/master/sub-departemens/'.$foreignSubDepartment.'/edit',
        ] as $url) {
            $this->get($url)->assertNotFound();
        }

        $userPayload = ['name' => 'Changed', 'username' => $foreignUser->username, 'whatsapp' => $foreignUser->whatsapp, 'email' => $foreignUser->email, 'departemen_id' => $foreignDepartment];
        $this->put('/master/users/'.$foreignUser->id, $userPayload)->assertNotFound();
        $this->delete('/master/users/'.$foreignUser->id)->assertNotFound();
        $this->put('/master/departemens/'.$foreignDepartment, ['nama' => 'CHANGED'])->assertNotFound();
        $this->delete('/master/departemens/'.$foreignDepartment)->assertNotFound();
        $this->put('/master/sub-departemens/'.$foreignSubDepartment, ['departemen_id' => $foreignDepartment, 'nama' => 'CHANGED'])->assertNotFound();
        $this->delete('/master/sub-departemens/'.$foreignSubDepartment)->assertNotFound();

        $this->assertDatabaseHas('users', ['id' => $foreignUser->id, 'name' => $foreignUser->name]);
        $this->assertDatabaseHas('departemen', ['id' => $foreignDepartment, 'nama' => 'MASTER FOREIGN']);
        $this->assertDatabaseHas('sub_departemen', ['id' => $foreignSubDepartment, 'nama' => 'MASTER FOREIGN']);
        Http::assertNothingSent();
    }
}

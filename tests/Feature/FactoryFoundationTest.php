<?php

namespace Tests\Feature;

use App\Models\Factory;
use App\Models\FactoryAccess;
use App\Models\FactoryAssignment;
use App\Models\Formulir;
use App\Models\Sample;
use App\Models\User;
use App\Notifications\SampelSiapDiproses;
use Database\Seeders\DepartemenSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FactoryFoundationTest extends TestCase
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
    }

    public function test_formulir_sampel_relation_resolves_its_parent_sample(): void
    {
        $factory = Factory::where('code', 'DALU1')->firstOrFail();
        $user = User::factory()->create(['username' => 'sample-relation', 'whatsapp' => '0800000006']);
        $user->factories()->attach($factory);
        $this->actingAs($user);
        $sampleId = DB::table('samples')->insertGetId([
            'factory_id' => $factory->id,
            'kode_sample' => 'RELATION-TEST',
            'diajukan_oleh' => 'QC',
            'kepada' => 'QC',
            'customer' => 'Pelanggan Uji',
            'model' => 'Model Uji',
            'spesifikasi' => 'Spec',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $formulirId = DB::table('formulirs')->insertGetId([
            'factory_id' => $factory->id,
            'sampel_id' => $sampleId,
            'size' => 'M',
            'qty_sampel_kirim' => 1,
            'running_ke' => 1,
            'tanggal_permintaan' => now()->toDateString(),
            'status' => 'Draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame($sampleId, (int) Formulir::withoutGlobalScopes()->findOrFail($formulirId)->sampel->id);
        $this->assertSame('RELATION-TEST', Formulir::withoutGlobalScopes()->with('sampel')->findOrFail($formulirId)->sampel->kode_sample);
    }

    public function test_department_seeder_uses_distinct_ids_for_each_department(): void
    {
        $this->seed(DepartemenSeeder::class);

        $departments = DB::table('departemen')->whereIn('nama', ['FQC', 'OFFICE QC'])->pluck('id', 'nama');

        $this->assertSame(9, (int) $departments['FQC']);
        $this->assertNotSame((int) $departments['FQC'], (int) $departments['OFFICE QC']);
    }

    public function test_gateway_failure_does_not_prevent_factory_scoped_database_notifications(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        Role::create(['name' => 'Quality Control']);
        $qc = User::factory()->create(['username' => 'qc-notification', 'whatsapp' => '0800000010']);
        $qc->assignRole('Quality Control');
        $qc->factories()->attach($first);

        $department = DB::table('departemen')->insertGetId(['factory_id' => null, 'nama' => 'LAYANAN BERSAMA', 'created_at' => now(), 'updated_at' => now()]);
        $subdepartment = DB::table('sub_departemen')->insertGetId(['factory_id' => null, 'departemen_id' => $department, 'code' => 'LAYANAN-UJI', 'nama' => 'LAYANAN UJI', 'urutan' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $recipients = [];
        foreach ([$first, $first, $second] as $index => $factory) {
            $recipient = User::factory()->create(['username' => 'recipient-'.$index, 'whatsapp' => '080000002'.$index]);
            $recipient->factories()->attach($factory, ['departemen_id' => $department]);
            $recipients[] = $recipient;
        }
        $sample = DB::table('samples')->insertGetId(['factory_id' => $first->id, 'kode_sample' => 'NOTIFICATION-TEST', 'diajukan_oleh' => 'QC', 'kepada' => 'QC', 'customer' => 'Pelanggan', 'model' => 'Model', 'spesifikasi' => 'Spec', 'created_at' => now(), 'updated_at' => now()]);
        $formulir = DB::table('formulirs')->insertGetId(['factory_id' => $first->id, 'sampel_id' => $sample, 'size' => 'M', 'qty_sampel_kirim' => 1, 'running_ke' => 1, 'tanggal_permintaan' => now()->toDateString(), 'status' => 'Draft', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('departemen_terlibat')->insert(['factory_id' => $first->id, 'formulir_id' => $formulir, 'sub_departemen_id' => $subdepartment, 'qty' => 1, 'created_at' => now(), 'updated_at' => now()]);

        config([
            'services.wa_gateway.enabled' => true,
            'services.wa_gateway.url' => 'https://wa.example.test/send',
            'services.wa_gateway.username' => 'user-uji',
            'services.wa_gateway.password' => 'sandi-uji',
            'services.wa_gateway.device_id' => 'device-uji',
        ]);
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('Gateway simulasi tidak tersedia');
        });

        $this->actingAs($qc)->put('/formulirs/'.$formulir, [
            'sampel_id' => $sample,
            'size' => 'M',
            'qty_sampel_kirim' => 1,
            'running_ke' => 1,
            'tanggal_permintaan' => now()->toDateString(),
            'status' => 'Proses',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame(2, $attempts);
        $this->assertDatabaseHas('formulirs', ['id' => $formulir, 'status' => 'Proses']);
        foreach (array_slice($recipients, 0, 2) as $recipient) {
            $notification = $recipient->notifications()->sole();
            $this->assertSame($first->id, $notification->data['factory_id']);
            $this->assertStringContainsString('[DALU1]', $notification->data['pesan']);
        }
        $this->assertSame(0, $recipients[2]->notifications()->count());
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_factories_exist_without_guessed_accounts_or_assignments(): void
    {
        $this->assertSame(['DALU1', 'DALU2'], Factory::orderBy('id')->pluck('code')->all());
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('factory_assignments', 0);
    }

    public function test_membership_scopes_reads_and_route_bindings(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $user = User::factory()->create(['username' => 'factory-test', 'whatsapp' => '0800000000']);
        $user->factories()->attach($first);
        foreach ([$first, $second] as $factory) {
            DB::table('samples')->insert(['factory_id' => $factory->id, 'kode_sample' => 'SAME', 'diajukan_oleh' => 'QC', 'kepada' => 'QC', 'customer' => 'Pelanggan', 'model' => 'Model', 'spesifikasi' => 'Spec', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->actingAs($user);
        $this->assertSame([$first->id], Sample::pluck('factory_id')->all());
        $foreign = DB::table('samples')->where('factory_id', $second->id)->value('id');
        $this->assertNull((new Sample)->resolveRouteBinding($foreign));
        $user->factories()->attach($second);
        $this->assertCount(2, Sample::all());
        Http::assertNothingSent();
    }

    public function test_search_filters_cannot_return_records_from_another_factory(): void
    {
        Role::create(['name' => 'Quality Control']);
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $user = User::factory()->create(['username' => 'search-dalu2', 'whatsapp' => '0800000005']);
        $user->assignRole('Quality Control');
        $user->factories()->attach($second);

        $firstSampleId = DB::table('samples')->insertGetId([
            'factory_id' => $first->id,
            'kode_sample' => 'SECRET-DALU1',
            'diajukan_oleh' => 'QC',
            'kepada' => 'QC',
            'customer' => 'PRIVATE-CUSTOMER',
            'model' => 'Model',
            'spesifikasi' => 'Spec',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $secondSampleId = DB::table('samples')->insertGetId([
            'factory_id' => $second->id,
            'kode_sample' => 'PUBLIC-DALU2',
            'diajukan_oleh' => 'QC',
            'kepada' => 'QC',
            'customer' => 'Customer',
            'model' => 'Model',
            'spesifikasi' => 'Spec',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $foreignFormulirId = DB::table('formulirs')->insertGetId([
            'factory_id' => $first->id,
            'sampel_id' => $firstSampleId,
            'size' => 'M',
            'qty_sampel_kirim' => 1,
            'running_ke' => 1,
            'tanggal_permintaan' => now()->toDateString(),
            'status' => 'PRIVATE-STATUS',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $secondFormulirId = DB::table('formulirs')->insertGetId([
            'factory_id' => $second->id,
            'sampel_id' => $secondSampleId,
            'size' => 'M',
            'qty_sampel_kirim' => 1,
            'running_ke' => 1,
            'tanggal_permintaan' => now()->toDateString(),
            'status' => 'Draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)
            ->get('/formulirs?search=PRIVATE-STATUS')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Formulir/Index')
                ->where('list_formulir.total', 0));

        $this->get('/samples?search=PRIVATE-CUSTOMER')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sample/Index')
                ->where('list_samples.total', 0));

        $this->put('/formulirs/'.$secondFormulirId, [
            'sampel_id' => $secondSampleId,
            'size' => 'M',
            'qty_sampel_kirim' => 1,
            'running_ke' => 1,
            'tanggal_permintaan' => now()->toDateString(),
            'status' => 'Selesai',
        ])->assertSessionHasErrors('status');

        $this->assertSame('Draft', DB::table('formulirs')->where('id', $secondFormulirId)->value('status'));
        $this->assertSame($first->id, (int) DB::table('formulirs')->where('id', $foreignFormulirId)->value('factory_id'));
    }

    public function test_factory_migration_preflight_rejects_duplicate_sample_codes_before_schema_changes(): void
    {
        $this->createLegacySchema();
        foreach ([1, 2] as $id) {
            DB::table('samples')->insert([
                'id' => $id,
                'kode_sample' => 'DUPLICATE',
                'diajukan_oleh' => 'QC',
                'kepada' => 'QC',
                'customer' => 'Pelanggan',
                'model' => 'Model',
                'spesifikasi' => 'Spec',
            ]);
        }

        try {
            (require database_path('migrations/2026_12_02_000001_add_factory_foundation.php'))->up();
            $this->fail('Migrasi harus menolak kode sampel duplikat.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Kode sampel lama duplikat', $exception->getMessage());
        }

        $this->assertFalse(Schema::hasTable('factories'));
        $this->assertFalse(Schema::hasColumn('samples', 'factory_id'));
    }

    public function test_factory_migration_preflight_rejects_orphan_relations_before_schema_changes(): void
    {
        $this->createLegacySchema();
        DB::statement('PRAGMA foreign_keys = OFF');
        DB::table('formulirs')->insert([
            'sampel_id' => 9999,
            'size' => 'M',
            'qty_sampel_kirim' => 1,
            'running_ke' => 1,
            'tanggal_permintaan' => now()->toDateString(),
            'status' => 'Draft',
        ]);
        DB::statement('PRAGMA foreign_keys = ON');

        try {
            (require database_path('migrations/2026_12_02_000001_add_factory_foundation.php'))->up();
            $this->fail('Migrasi harus menolak relasi orphan.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('formulirs.sampel_id', $exception->getMessage());
        }

        $this->assertFalse(Schema::hasTable('factories'));
        $this->assertFalse(Schema::hasColumn('formulirs', 'factory_id'));
    }

    public function test_factory_migration_refuses_automatic_rollback(): void
    {
        $migration = require database_path('migrations/2026_12_02_000001_add_factory_foundation.php');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Migrasi multi-pabrik tidak boleh dibatalkan otomatis');
        $migration->down();
    }

    public function test_legacy_backfill_preserves_ids_and_does_not_assign_unverified_names(): void
    {
        $this->createLegacySchema();
        DB::table('users')->insert([
            ['id' => 5, 'name' => 'Sarah halawa', 'username' => 'legacy-sarah', 'email' => 'sarah@example.test', 'password' => 'not-used', 'whatsapp' => '0800000001'],
            ['id' => 32, 'name' => 'Bukan Dina', 'username' => 'legacy-other', 'email' => 'other@example.test', 'password' => 'not-used', 'whatsapp' => '0800000002'],
        ]);
        (require database_path('migrations/2026_12_02_000001_add_factory_foundation.php'))->up();
        $this->assertSame([5, 32], DB::table('users')->orderBy('id')->pluck('id')->all());
        $this->assertDatabaseHas('factory_assignments', ['user_id' => 5, 'responsibility' => 'qc']);
        $this->assertDatabaseMissing('factory_assignments', ['user_id' => 32]);
        $this->assertSame(2, DB::table('factory_user')->where('user_id', 5)->count());
        $this->assertSame(1, DB::table('factory_user')->where('user_id', 32)->count());
    }

    private function createLegacySchema(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate:fresh', ['--path' => 'database/migrations/0001_01_01_000000_create_users_table.php', '--force' => true])->assertExitCode(0);
        foreach (glob(database_path('migrations/*.php')) as $path) {
            if (str_contains($path, '0001_01_01_000000') || str_contains($path, '2026_12_02_000001_add_factory_foundation')) {
                continue;
            }
            (require $path)->up();
        }
    }

    public function test_admin_cannot_sign_even_with_qc_role(): void
    {
        Role::create(['name' => 'admin']);
        Role::create(['name' => 'Quality Control']);
        $user = User::factory()->create(['username' => 'factory-test', 'whatsapp' => '0800000000']);
        $user->assignRole(['admin', 'Quality Control']);
        $factory = Factory::firstOrFail();
        $this->actingAs($user)->withSession(['factory_id' => $factory->id]);
        $this->expectException(HttpException::class);
        FactoryAccess::requireAssignment($factory->id, 'qc');
    }

    public function test_assignment_rejects_admin_wrong_role_and_non_member(): void
    {
        Role::create(['name' => 'admin']);
        Role::create(['name' => 'Quality Control']);
        $factory = Factory::firstOrFail();
        $admin = User::factory()->create(['username' => 'admin-assignment', 'whatsapp' => '0800000001']);
        $admin->assignRole(['admin', 'Quality Control']);
        $member = User::factory()->create(['username' => 'member-assignment', 'whatsapp' => '0800000002']);
        $member->factories()->attach($factory);

        foreach ([$admin, $member] as $user) {
            try {
                FactoryAssignment::create(['factory_id' => $factory->id, 'user_id' => $user->id, 'responsibility' => 'qc']);
                $this->fail('Penugasan tidak sah harus ditolak.');
            } catch (ValidationException) {
                $this->assertDatabaseMissing('factory_assignments', ['user_id' => $user->id]);
            }
        }
    }

    public function test_manager_and_pdf_routes_reject_formulirs_from_other_factories(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $user = User::factory()->create(['username' => 'manager-dalu2', 'whatsapp' => '0800000004']);
        $user->assignRole(Role::create(['name' => 'QC Manager']));
        $user->factories()->attach($second);

        $sampleId = DB::table('samples')->insertGetId([
            'factory_id' => $first->id,
            'kode_sample' => 'DALU1-PRIVATE',
            'diajukan_oleh' => 'QC',
            'kepada' => 'QC',
            'customer' => 'Pelanggan',
            'model' => 'Model',
            'spesifikasi' => 'Spec',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $formulirId = DB::table('formulirs')->insertGetId([
            'factory_id' => $first->id,
            'sampel_id' => $sampleId,
            'size' => 'M',
            'qty_sampel_kirim' => 1,
            'running_ke' => 1,
            'tanggal_permintaan' => now()->toDateString(),
            'status' => 'Proses',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)
            ->get('/persetujuan-manager/'.$formulirId)
            ->assertNotFound();

        $this->get('/pdf/formulir/'.$formulirId)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_notifications_are_scoped_and_marked_read_per_factory(): void
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $user = User::factory()->create(['username' => 'notification-scope', 'whatsapp' => '0800000003']);
        $user->factories()->attach([$first->id, $second->id]);
        $user->notify(new SampelSiapDiproses('Pesan satu', '/satu', $first->id));
        $user->notify(new SampelSiapDiproses('Pesan dua', '/dua', $second->id));

        $this->actingAs($user)->get('/notifikasi/index?factory_id='.$first->id)->assertOk();
        $this->withSession([])->post('/notifikasi/tandai-semua-dibaca?factory_id='.$first->id)->assertRedirect();

        $this->assertSame(1, $user->notifications()->whereNotNull('read_at')->count());
        $this->assertSame($first->id, (int) $user->notifications()->whereNotNull('read_at')->first()->data['factory_id']);
    }

    public function test_all_transaction_direct_routes_reject_foreign_factory_ids(): void
    {
        foreach (['Quality Control', 'QC Manager', 'Factory Manager'] as $role) {
            Role::create(['name' => $role]);
        }
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $user = User::factory()->create(['username' => 'direct-route-auditor', 'whatsapp' => '62810000999']);
        $user->assignRole(['Quality Control', 'QC Manager', 'Factory Manager']);
        $user->factories()->attach($first);

        $department = DB::table('departemen')->insertGetId(['factory_id' => $second->id, 'nama' => 'FOREIGN ROUTE', 'created_at' => now(), 'updated_at' => now()]);
        $subDepartment = DB::table('sub_departemen')->insertGetId(['factory_id' => $second->id, 'departemen_id' => $department, 'code' => 'FOREIGN_ROUTE', 'nama' => 'FOREIGN ROUTE', 'urutan' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $sample = DB::table('samples')->insertGetId(['factory_id' => $second->id, 'kode_sample' => 'FOREIGN-ROUTE', 'diajukan_oleh' => 'QC', 'kepada' => 'QC', 'customer' => 'Pelanggan', 'model' => 'Model', 'spesifikasi' => 'Spec', 'created_at' => now(), 'updated_at' => now()]);
        $form = DB::table('formulirs')->insertGetId(['factory_id' => $second->id, 'sampel_id' => $sample, 'size' => 'M', 'qty_sampel_kirim' => 1, 'running_ke' => 1, 'tanggal_permintaan' => now()->toDateString(), 'status' => 'Proses', 'created_at' => now(), 'updated_at' => now()]);
        $task = DB::table('departemen_terlibat')->insertGetId(['factory_id' => $second->id, 'formulir_id' => $form, 'sub_departemen_id' => $subDepartment, 'qty' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($user);

        foreach ([
            '/samples/'.$sample,
            '/samples/'.$sample.'/edit',
            '/formulirs/'.$form,
            '/formulirs/'.$form.'/edit',
            '/formulirs/'.$form.'/preview',
            '/formulirs/'.$form.'/departemen/create',
            '/formulirs/'.$form.'/departemen/'.$task.'/edit',
            '/tugas-produksi/'.$task.'/edit',
            '/tugas-produksi/'.$task.'/show',
            '/persetujuan-manager/'.$form,
            '/pdf/formulir/'.$form,
        ] as $url) {
            $this->get($url)->assertNotFound();
        }

        $samplePayload = ['factory_id' => $first->id, 'kode_sample' => 'CHANGED', 'diajukan_oleh' => 'QC', 'kepada' => 'QC', 'customer' => 'Pelanggan', 'model' => 'Model', 'spesifikasi' => 'Spec'];
        $formPayload = ['sampel_id' => $sample, 'size' => 'L', 'qty_sampel_kirim' => 2, 'running_ke' => 1, 'tanggal_permintaan' => now()->toDateString(), 'status' => 'Draft'];
        $taskPayload = ['sub_departemen_id' => $subDepartment, 'qty' => 2];

        $this->put('/samples/'.$sample, $samplePayload)->assertNotFound();
        $this->delete('/samples/'.$sample)->assertNotFound();
        $this->put('/formulirs/'.$form, $formPayload)->assertNotFound();
        $this->delete('/formulirs/'.$form)->assertNotFound();
        $this->post('/formulirs/'.$form.'/departemen', $taskPayload)->assertNotFound();
        $this->put('/formulirs/'.$form.'/departemen/'.$task, $taskPayload)->assertNotFound();
        $this->delete('/formulirs/'.$form.'/departemen/'.$task)->assertNotFound();
        $this->patch('/formulirs/'.$form.'/departemen/'.$task.'/paraf-qc')->assertNotFound();
        $this->patch('/formulirs/'.$form.'/departemen/'.$task.'/paraf-spv')->assertNotFound();
        $this->put('/tugas-produksi/'.$task, $taskPayload)->assertNotFound();
        $this->patch('/tugas-produksi/'.$task.'/terima')->assertNotFound();
        $this->post('/persetujuan-manager/'.$form.'/paraf-pemeriksa')->assertNotFound();
        $this->post('/persetujuan-manager/'.$form.'/paraf-penyetuju')->assertNotFound();

        $this->assertDatabaseHas('samples', ['id' => $sample, 'kode_sample' => 'FOREIGN-ROUTE']);
        $this->assertDatabaseHas('formulirs', ['id' => $form, 'size' => 'M', 'status' => 'Proses']);
        $this->assertDatabaseHas('departemen_terlibat', ['id' => $task, 'qty' => 1, 'tanggal_diterima' => null, 'paraf_qc' => null, 'paraf_spv' => null]);
        Http::assertNothingSent();
    }
}

<?php

namespace Tests\Feature;

use App\Models\Factory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MonitoringParafFactoryIsolationTest extends TestCase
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

    public function test_qc_member_of_one_factory_cannot_see_other_factory_on_all_monitoring_routes(): void
    {
        [$first, $second, $forms] = $this->monitoringFixture();
        $qc = $this->qcUser('qc-satu-pabrik', [$first->id]);

        $this->actingAs($qc);

        foreach ($this->routes() as $stage => $route) {
            $this->assertRouteContainsExactly($route, [$forms[$first->id][$stage]]);
            $this->assertNotContains($forms[$second->id][$stage], $this->routeIds($route));
        }

    }

    public function test_admin_sees_only_selected_factory_on_all_monitoring_routes(): void
    {
        [$first, $second, $forms] = $this->monitoringFixture();
        $admin = User::factory()->create(['username' => 'admin-monitoring', 'whatsapp' => '628100000001']);
        $admin->assignRole('admin');

        $this->actingAs($admin)->withSession(['factory_id' => $second->id]);

        foreach ($this->routes() as $stage => $route) {
            $this->assertRouteContainsExactly($route, [$forms[$second->id][$stage]]);
            $this->assertNotContains($forms[$first->id][$stage], $this->routeIds($route));
        }

    }

    public function test_qc_member_of_two_factories_sees_both_when_each_form_matches_the_route_stage(): void
    {
        [$first, $second, $forms] = $this->monitoringFixture();
        $qc = $this->qcUser('qc-dua-pabrik', [$first->id, $second->id]);

        $this->actingAs($qc);

        foreach ($this->routes() as $stage => $route) {
            $this->assertRouteContainsExactly($route, [
                $forms[$first->id][$stage],
                $forms[$second->id][$stage],
            ]);
        }

    }

    private function monitoringFixture(): array
    {
        $first = Factory::where('code', 'DALU1')->firstOrFail();
        $second = Factory::where('code', 'DALU2')->firstOrFail();
        $signer = User::factory()->create(['username' => 'penanda-tangan-monitoring', 'whatsapp' => '628100000002']);
        $forms = [];

        foreach ([$first, $second] as $factory) {
            $department = DB::table('departemen')->insertGetId([
                'factory_id' => $factory->id,
                'nama' => 'FQC '.$factory->code,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $subDepartment = DB::table('sub_departemen')->insertGetId([
                'factory_id' => $factory->id,
                'departemen_id' => $department,
                'code' => 'FQC',
                'nama' => 'FQC',
                'urutan' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach (array_keys($this->routes()) as $stage) {
                $sample = DB::table('samples')->insertGetId([
                    'factory_id' => $factory->id,
                    'kode_sample' => $factory->code.'-'.strtoupper($stage),
                    'diajukan_oleh' => 'QC',
                    'kepada' => 'QC',
                    'customer' => 'Pelanggan',
                    'model' => 'Model',
                    'spesifikasi' => 'Spesifikasi',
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
                    'diperiksa_oleh' => $stage === 'parinton' ? $signer->id : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('departemen_terlibat')->insert([
                    'factory_id' => $factory->id,
                    'formulir_id' => $form,
                    'sub_departemen_id' => $subDepartment,
                    'qty' => 1,
                    'paraf_qc' => in_array($stage, ['fqc_spv', 'afrida', 'parinton'], true) ? $signer->id : null,
                    'paraf_spv' => in_array($stage, ['sarah', 'afrida', 'parinton'], true) ? $signer->id : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $forms[$factory->id][$stage] = $form;
            }
        }

        return [$first, $second, $forms];
    }

    private function qcUser(string $username, array $factoryIds): User
    {
        $user = User::factory()->create([
            'username' => $username,
            'whatsapp' => '6282'.fake()->unique()->numerify('##########'),
        ]);
        $user->assignRole('Quality Control');
        $user->factories()->attach($factoryIds);

        return $user;
    }

    private function routes(): array
    {
        return [
            'sarah' => '/monitoring-paraf/sarah',
            'fqc_spv' => '/monitoring-paraf/fqc',
            'afrida' => '/monitoring-paraf/afrida',
            'parinton' => '/monitoring-paraf/parinton',
        ];
    }

    private function assertRouteContainsExactly(string $route, array $expectedIds): void
    {
        sort($expectedIds);

        $this->get($route)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('MonitoringParaf/Index')
                ->where('list_formulir.total', count($expectedIds))
                ->where('list_formulir.data', function ($rows) use ($expectedIds) {
                    $actualIds = collect($rows)->pluck('id')->sort()->values()->all();

                    return $actualIds === $expectedIds;
                }));
    }

    private function routeIds(string $route): array
    {
        $response = $this->get($route)->assertOk();

        return collect($response->inertiaProps('list_formulir.data'))->pluck('id')->all();
    }
}

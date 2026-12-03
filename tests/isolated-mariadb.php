<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__).'/vendor/autoload.php';

$phase = 'bootstrap';
$checks = 0;
$check = function (bool $condition, string $message) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};

try {
    putenv('WHATSAPP_NOTIFIKASI=false');
    $_ENV['WHATSAPP_NOTIFIKASI'] = $_SERVER['WHATSAPP_NOTIFIKASI'] = 'false';
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $check($app->environment('local'), 'Lingkungan bukan local.');
    $check(! $app->configurationIsCached(), 'Cache konfigurasi harus tidak aktif.');
    config(['services.wa_gateway.enabled' => false, 'queue.default' => 'null', 'cache.default' => 'array', 'session.driver' => 'array']);
    Http::preventStrayRequests();
    $check(env('WHATSAPP_NOTIFIKASI') === false && config('services.wa_gateway.enabled') === false, 'WA harus nonaktif.');
    $phase = 'preflight sumber baca-saja';
    $source = DB::connection();
    $resolved = $source->getConfig();
    $check(in_array($resolved['driver'], ['mysql', 'mariadb'], true), 'Driver sumber bukan MariaDB/MySQL.');
    $check(in_array($resolved['host'], ['127.0.0.1', 'localhost', '::1'], true), 'Host bukan loopback eksplisit.');
    $check(empty($resolved['unix_socket']), 'Socket khusus ditolak.');
    $check($source->selectOne('SELECT DATABASE() AS db')->db === 'sisamsul', 'Database sumber bukan sisamsul.');
    $check(str_contains($source->selectOne('SELECT VERSION() AS version')->version, 'MariaDB'), 'Server bukan MariaDB.');
    $envHash = hash_file('sha256', dirname(__DIR__).'/.env');
    $options = $resolved['options'] ?? [];
    $options[PDO::ATTR_ERRMODE] = PDO::ERRMODE_EXCEPTION;
    $admin = new PDO('mysql:host='.$resolved['host'].';port='.($resolved['port'] ?? 3306).';charset=utf8mb4', $resolved['username'], $resolved['password'], $options);
    $check($admin->query('SELECT DATABASE()')->fetchColumn() === null, 'Koneksi CREATE harus tanpa database.');
    $phase = 'CREATE DATABASE sisamsul_testing';
    $admin->exec('CREATE DATABASE IF NOT EXISTS `sisamsul_testing` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $admin = null;
    $testConfig = array_replace($resolved, ['driver' => 'mariadb', 'name' => 'isolated_testing', 'database' => 'sisamsul_testing', 'url' => null, 'prefix' => '', 'read' => null, 'write' => null]);
    DB::purge();
    config(['database.connections' => ['isolated_testing' => $testConfig], 'database.default' => 'isolated_testing']);
    DB::setDefaultConnection('isolated_testing');
    $app->forgetInstance('db.schema');
    Schema::clearResolvedInstance('db.schema');
    $db = DB::connection('isolated_testing');
    $guard = function () use ($db, $check): void {
        $check(app()->environment('local') && config('services.wa_gateway.enabled') === false, 'Lingkungan/WA tidak aman.');
        $check(DB::getDefaultConnection() === 'isolated_testing', 'Default tidak terisolasi.');
        $check($db->selectOne('SELECT DATABASE() AS db')->db === 'sisamsul_testing', 'Target bukan sisamsul_testing.');
        $check($db->getConfig('url') === null && $db->getConfig('driver') === 'mariadb', 'Konfigurasi isolasi salah.');
    };
    $tables = fn (): array => array_map(fn ($row) => array_values((array) $row)[0], $db->select('SHOW TABLES'));
    $guard();
    $existing = $tables();
    if ($existing !== []) {
        echo 'INSPEKSI target: '.implode(', ', $existing)."\n";
        foreach ($existing as $table) {
            echo $table.': '.$db->table($table)->count()." baris\n";
        }
    }
    $emptyRepository = $existing === ['migrations'] && $db->table('migrations')->count() === 0;
    $resume = false;
    if (count($existing) === 21 && in_array('departemen_terlibat', $existing, true) && ! in_array('factories', $existing, true)) {
        $expectedCounts = ['migrations' => 13, 'departemen' => 2, 'sub_departemen' => 2, 'users' => 2, 'samples' => 1, 'formulirs' => 1, 'departemen_terlibat' => 1];
        $resume = true;
        foreach ($existing as $table) {
            $resume = $resume && $db->table($table)->count() === ($expectedCounts[$table] ?? 0);
        }
        $resume = $resume && $db->table('users')->orderBy('id')->pluck('email')->all() === ['isolated701@example.invalid', 'isolated702@example.invalid'];
        $resume = $resume && $db->table('departemen')->orderBy('id')->pluck('nama')->all() === ['ISOLATED PRODUCTION', 'ISOLATED SHARED'];
        $resume = $resume && $db->table('samples')->where('id', 701)->value('kode_sample') === 'ISOLATED-701';
        $resume = $resume && $db->table('departemen_terlibat')->where('id', 701)->where('formulir_id', 701)->where('sub_departemen_id', 701)->where('paraf_qc', 701)->where('paraf_spv', 702)->exists();
    }
    $check($existing === [] || $emptyRepository || $resume, 'sisamsul_testing tidak kosong; kepemilikan tidak terbukti. Operasi destruktif ditolak.');
    echo 'PASS preflight: local, loopback, sumber sisamsul baca-saja, MariaDB, WA=false; sisamsul_testing '.($resume ? 'fixture sintetis milik skrip' : 'tanpa data aplikasi')."\n";
    $migrate = function (array $paths) use ($guard, $check): void {
        $guard();
        $result = Artisan::call('migrate', ['--database' => 'isolated_testing', '--path' => $paths, '--force' => true]);
        $check($result === 0, 'Migrasi gagal.');
        $guard();
    };
    $foundation = 'database/migrations/2026_12_02_000001_add_factory_foundation.php';
    $paths = array_map(fn ($path) => 'database/migrations/'.basename($path), glob(dirname(__DIR__).'/database/migrations/*.php'));
    $phase = 'migrasi pra-fondasi';
    $migrate(array_values(array_diff($paths, [$foundation])));
    $check($db->table('migrations')->count() === count($paths) - 1, 'Jumlah migrasi pra-fondasi salah.');
    $phase = 'fixture sintetis';
    if (! $resume) {
        $db->table('departemen')->insert([['id' => 701, 'nama' => 'ISOLATED PRODUCTION'], ['id' => 702, 'nama' => 'ISOLATED SHARED']]);
        $db->table('sub_departemen')->insert([['id' => 701, 'departemen_id' => 701, 'urutan' => 1, 'nama' => 'ISOLATED PROCESS'], ['id' => 702, 'departemen_id' => 702, 'urutan' => 2, 'nama' => 'GLAZE']]);
        foreach ([701 => 701, 702 => 702] as $id => $department) {
            $db->table('users')->insert(['id' => $id, 'name' => 'Synthetic '.$id, 'username' => 'isolated'.$id, 'whatsapp' => '0', 'email' => 'isolated'.$id.'@example.invalid', 'password' => password_hash('isolated-disabled', PASSWORD_BCRYPT), 'departemen_id' => $department]);
        }
        $sample = ['id' => 701, 'kode_sample' => 'ISOLATED-701', 'diajukan_oleh' => 'Synthetic', 'kepada' => 'Synthetic', 'customer' => 'Synthetic', 'model' => 'Synthetic', 'spesifikasi' => 'Synthetic'];
        $db->table('samples')->insert($sample);
        $db->table('formulirs')->insert(['id' => 701, 'sampel_id' => 701, 'size' => 'TEST', 'qty_sampel_kirim' => 1, 'running_ke' => 1, 'tanggal_permintaan' => '2026-12-03', 'status' => 'Selesai', 'diperiksa_oleh' => 701, 'disetujui_oleh' => 702]);
        $db->table('departemen_terlibat')->insert(['id' => 701, 'formulir_id' => 701, 'sub_departemen_id' => 701, 'tanggal_diterima' => '2026-12-03 08:00:00', 'tanggal_selesai' => '2026-12-03 09:00:00', 'diterima_oleh' => 701, 'qty' => 1, 'paraf_qc' => 701, 'paraf_spv' => 702, 'data_tambahan' => json_encode(['actual' => 1]), 'item_pemeriksaan' => json_encode(['synthetic' => true])]);
    }
    $sample = (array) $db->table('samples')->where('id', 701)->first();
    $snapshot = function () use ($db, $tables): array {
        $result = [];
        foreach ($tables() as $table) {
            $ddl = array_values((array) $db->selectOne('SHOW CREATE TABLE `'.$table.'`'))[1];
            $rows = array_map(fn ($row) => (array) $row, $db->table($table)->get()->all());
            usort($rows, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
            $result[$table] = ['ddl' => $ddl, 'rows' => $rows];
        }
        ksort($result);

        return $result;
    };
    $backup = $snapshot();
    $signature = hash('sha256', serialize($backup));
    echo 'PASS snapshot pra-fondasi: '.count($backup).' tabel; SHA256 '.$signature."\n";
    $phase = 'preflight duplikasi dan orphan';
    $rejectFoundation = function (string $expected) use ($foundation, $check, $db, $guard): void {
        $guard();
        try {
            (require dirname(__DIR__).'/'.$foundation)->up();
        } catch (RuntimeException $exception) {
            $check(str_contains($exception->getMessage(), $expected), 'Alasan penolakan preflight salah.');
            $check(! $db->getSchemaBuilder()->hasTable('factories') && ! $db->getSchemaBuilder()->hasColumn('samples', 'factory_id'), 'Preflight sudah mengubah DDL.');

            return;
        }
        throw new RuntimeException('Preflight tidak menolak data rusak.');
    };
    $db->beginTransaction();
    try {
        $duplicateLegacy = $sample;
        $duplicateLegacy['id'] = 703;
        $db->table('samples')->insert($duplicateLegacy);
        $rejectFoundation('duplikat');
    } finally {
        $db->rollBack();
    }
    $db->beginTransaction();
    try {
        $db->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $db->table('users')->where('id', 701)->update(['departemen_id' => 999999]);
        } finally {
            $db->statement('SET FOREIGN_KEY_CHECKS=1');
        }
        $rejectFoundation('orphan');
    } finally {
        $db->rollBack();
    }
    $db->statement('ALTER TABLE `sisamsul_testing`.`samples` AUTO_INCREMENT = 702');
    $backup = $snapshot();
    $signature = hash('sha256', serialize($backup));
    try {
        (require dirname(__DIR__).'/'.$foundation)->down();
        throw new RuntimeException('Rollback otomatis tidak diblokir.');
    } catch (LogicException $exception) {
        $check(str_contains($exception->getMessage(), 'tidak boleh'), 'Penolakan rollback salah.');
    }
    echo "PASS preflight duplikasi/orphan sebelum DDL; rollback otomatis ditolak\n";
    $phase = 'fondasi dan validasi';
    $migrate([$foundation]);
    $one = $db->table('factories')->where('code', 'DALU1')->value('id');
    $two = $db->table('factories')->where('code', 'DALU2')->value('id');
    $check($db->table('factories')->count() === 2, 'Jumlah factory salah.');
    foreach (['users', 'departemen', 'sub_departemen', 'samples', 'formulirs', 'departemen_terlibat'] as $table) {
        $current = $db->table($table)->orderBy('id')->get()->keyBy('id');
        $check($current->count() === count($backup[$table]['rows']), 'Jumlah backfill berubah: '.$table);
        foreach ($backup[$table]['rows'] as $old) {
            $row = (array) $current[$old['id']];
            foreach ($old as $column => $value) {
                $check($row[$column] === $value, 'Riwayat berubah: '.$table.'.'.$column);
            }
            $shared = in_array($table, ['departemen', 'sub_departemen'], true) && $old['id'] === 702;
            $check($row['factory_id'] === ($shared ? null : $one), 'Backfill factory salah: '.$table);
        }
    }
    $check($db->table('factory_user')->count() === 3, 'Membership sintetis salah.');
    $check($db->table('factory_assignments')->count() === 0, 'Mapping akun sintetis tidak boleh ditebak.');
    $check($db->table('sub_departemen')->where('id', 701)->value('code') === 'ISOLATED_PROCESS', 'Kode tahap salah.');
    $expectConstraint = function (Closure $operation) use ($check): void {
        try {
            $operation();
        } catch (QueryException $exception) {
            $check(($exception->errorInfo[0] ?? null) === '23000', 'SQLSTATE bukan constraint.');

            return;
        }
        throw new RuntimeException('Constraint tidak menolak data.');
    };
    $duplicate = $sample;
    unset($duplicate['id']);
    $duplicate['factory_id'] = $one;
    $expectConstraint(fn () => $db->table('samples')->insert($duplicate));
    $duplicate['factory_id'] = $two;
    $db->table('samples')->insert($duplicate);
    $check($db->table('samples')->where('kode_sample', 'ISOLATED-701')->count() === 2, 'Kode lintas factory ditolak.');
    $expectConstraint(fn () => $db->table('samples')->where('factory_id', $two)->update(['factory_id' => 999999]));
    $expectConstraint(fn () => $db->table('factory_assignments')->insert(['factory_id' => $two, 'user_id' => 701, 'responsibility' => 'qc']));
    $foreignKeys = $db->select('SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL');
    foreach ($foreignKeys as $key) {
        $orphan = $db->table($key->TABLE_NAME.' as child')->leftJoin($key->REFERENCED_TABLE_NAME.' as parent', 'child.'.$key->COLUMN_NAME, '=', 'parent.'.$key->REFERENCED_COLUMN_NAME)->whereNotNull('child.'.$key->COLUMN_NAME)->whereNull('parent.'.$key->REFERENCED_COLUMN_NAME)->exists();
        $check(! $orphan, 'Orphan FK ditemukan.');
    }
    $check($db->table('migrations')->count() === count($paths), 'Jumlah migrasi fondasi salah.');
    echo 'PASS fondasi: '.count($paths).' migrasi; ID/riwayat/paraf tetap; 2 factory, 3 membership, 0 assignment tebakan; unik per factory; '.count($foreignKeys)." kolom FK tanpa orphan\n";
    $phase = 'pemulihan snapshot hanya target';
    $guard();
    $check($tables() === array_keys($snapshot()), 'Daftar tabel berubah.');
    $db->statement('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach ($tables() as $table) {
            $guard();
            $db->statement('DROP TABLE `sisamsul_testing`.`'.$table.'`');
        }
        foreach ($backup as $table => $saved) {
            $db->statement($saved['ddl']);
            foreach ($saved['rows'] as $row) {
                $db->table($table)->insert($row);
            }
        }
    } finally {
        $db->statement('SET FOREIGN_KEY_CHECKS=1');
    }
    $check(hash('sha256', serialize($snapshot())) === $signature, 'Snapshot pemulihan tidak identik.');
    echo "PASS restore: skema dan seluruh baris pra-fondasi identik; snapshot memori, bukan dump disk\n";
    $phase = 'migrasi ulang pascapemulihan';
    $migrate([$foundation]);
    $check($db->table('departemen_terlibat')->where('id', 701)->value('paraf_spv') === 702, 'Paraf pascapemulihan berubah.');
    $check(hash_file('sha256', dirname(__DIR__).'/.env') === $envHash, '.env berubah.');
    $guard();
    echo "PASS migrasi ulang setelah restore; .env identik; hanya sisamsul_testing dimutasi\n";
    echo 'TOTAL '.$checks." pemeriksaan lulus. Target dipertahankan; eksekusi berikutnya menolak DB tidak kosong.\n";
} catch (Throwable $exception) {
    if ($exception instanceof InvalidArgumentException && preg_match('/^Database connection \[[a-zA-Z0-9_]+\] not configured\.$/', $exception->getMessage())) {
        fwrite(STDERR, $exception->getMessage()."\n");
        foreach ($exception->getTrace() as $frame) {
            fwrite(STDERR, basename($frame['file'] ?? '').':'.($frame['line'] ?? 0).' '.($frame['function'] ?? '')."\n");
        }
    }
    fwrite(STDERR, 'STOP fase '.$phase.'; '.get_class($exception).'; detail koneksi/SQL disembunyikan. '.($exception instanceof RuntimeException && ! $exception instanceof PDOException && ! $exception instanceof QueryException ? $exception->getMessage() : 'Periksa hak akses, koneksi, atau skema tanpa mencetak kredensial.')."\n");
    exit(1);
}

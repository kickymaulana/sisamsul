<?php

namespace App\Http\Controllers;

use App\Models\DepartemenTerlibat;
use App\Models\FactoryAccess;
use App\Models\Formulir;
use App\Models\SubDepartemen;
use App\Notifications\SampelSiapDiproses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class DepartemenTerlibatController extends Controller
{
    public function create(Formulir $formulir)
    {
        return Inertia::render('Formulir/Departemen/Create', [
            'formulir' => $formulir->load(['factory:id,code,name', 'sampel']),
            'list_sub_departemen' => SubDepartemen::has('departemen')
                ->with('departemen')
                ->where(function ($query) use ($formulir) {
                    $query->where('factory_id', $formulir->factory_id)
                        ->orWhereNull('factory_id');
                })
                ->orderBy('urutan')
                ->get(),
        ]);
    }

    public function store(Request $request, Formulir $formulir)
    {
        $validated = $request->validate([
            'sub_departemen_id' => [
                'required',
                Rule::exists('sub_departemen', 'id')->where(fn ($query) => $query
                    ->where(function ($query) use ($formulir) {
                        $query->where('factory_id', $formulir->factory_id)
                            ->orWhereNull('factory_id');
                    })),
            ],
            'qty' => 'required|integer',
            'item_pemeriksaan' => 'nullable|array',
            'data_tambahan' => 'nullable|array',
        ]);

        $formulir->departemen_terlibat()->create($validated);

        return redirect()->route('formulirs.show', $formulir->id)
            ->with('success', 'Departemen berhasil ditambahkan ke alur proses.');
    }

    public function edit(Formulir $formulir, DepartemenTerlibat $departemen_terlibat, Request $request)
    {
        abort_unless((int) $departemen_terlibat->formulir_id === $formulir->id, 404);
        // Load relasi agar nama muncul di frontend
        $departemen_terlibat->load('sub_departemen');

        return Inertia::render('Formulir/Departemen/Edit', [
            'formulir' => $formulir->load(['factory:id,code,name', 'sampel']),
            // Tambahkan atribut nama_departemen secara manual agar sesuai dengan pemanggilan di Vue
            'departemen_terlibat' => array_merge($departemen_terlibat->toArray(), [
                'nama_departemen' => $departemen_terlibat->sub_departemen?->nama ?? 'N/A',
            ]),
            'list_sub_departemen' => SubDepartemen::with('departemen')
                ->where(function ($query) use ($formulir) {
                    $query->where('factory_id', $formulir->factory_id)
                        ->orWhereNull('factory_id');
                })
                ->orderBy('urutan')
                ->get(),
            'filters' => [
                'page' => $request->query('page', 1),
                'search' => $request->query('search', ''),
            ],
        ]);
    }

    public function update(Request $request, Formulir $formulir, DepartemenTerlibat $departemen_terlibat)
    {
        abort_unless((int) $departemen_terlibat->formulir_id === $formulir->id, 404);
        $validated = $request->validate([
            'sub_departemen_id' => [
                'required',
                Rule::exists('sub_departemen', 'id')->where(fn ($query) => $query
                    ->where(function ($query) use ($formulir) {
                        $query->where('factory_id', $formulir->factory_id)
                            ->orWhereNull('factory_id');
                    })),
            ],
            'qty' => 'required|integer',
            'item_pemeriksaan' => 'nullable|array',
            'data_tambahan' => 'nullable|array',
        ]);

        // Update data (Laravel otomatis menghandle JSON casting karena sudah ada di Model)
        $departemen_terlibat->update($validated);

        return redirect()->route('formulirs.show', [
            'formulir' => $formulir->id,
            'page' => $request->query('page', 1),
            'search' => $request->query('search', ''),
        ])
            ->with('success', 'Alur departemen berhasil diperbarui.');
    }

    public function destroy(Formulir $formulir, DepartemenTerlibat $departemen_terlibat)
    {
        abort_unless((int) $departemen_terlibat->formulir_id === $formulir->id, 404);
        // 1. Hapus data dari database
        $departemen_terlibat->delete();

        // 2. Kembalikan ke halaman show formulir dengan pesan sukses
        return redirect()->route('formulirs.show', $formulir->id)
            ->with('success', 'Alur proses departemen berhasil dihapus.');
    }

    public function parafQc(Formulir $formulir, DepartemenTerlibat $departemen_terlibat)
    {
        abort_unless((int) $departemen_terlibat->formulir_id === $formulir->id, 404);
        FactoryAccess::requireAssignment((int) $formulir->factory_id, 'qc');
        abort_unless($formulir->status === 'Proses', 409);
        abort_unless($departemen_terlibat->tanggal_diterima !== null, 409);
        abort_unless($departemen_terlibat->paraf_qc === null, 409);
        // 1. Update status paraf QC user yang sedang login
        $departemen_terlibat->update([
            'paraf_qc' => auth()->id(),
        ]);

        // 2. Cari departemen berikutnya berdasarkan urutan sub_departemen
        $nextDeptTerlibat = DepartemenTerlibat::query()
            ->join('sub_departemen', 'departemen_terlibat.sub_departemen_id', '=', 'sub_departemen.id')
            ->where('departemen_terlibat.formulir_id', $formulir->id)
            ->where('sub_departemen.urutan', '>', $departemen_terlibat->sub_departemen->urutan)
            ->orderBy('sub_departemen.urutan', 'asc')
            ->select('departemen_terlibat.*')
            ->first();

        if ($nextDeptTerlibat) {
            // --- JIKA ADA DEPARTEMEN LANJUTAN ---

            $targetDeptId = $nextDeptTerlibat->sub_departemen->departemen_id;
            $namaSubDeptNext = $nextDeptTerlibat->sub_departemen->nama;
            $nomorSampel = $formulir->sampel->kode_sample ?? 'N/A';

            // Ambil semua User dengan role Manager ATAU Supervisor di departemen tersebut
            $penerimaNotif2 = FactoryAccess::departmentRecipients((int) $formulir->factory_id, $targetDeptId);
            $penerimaNotif = $penerimaNotif2->filter(fn ($user) => $user->hasAnyRole(['Manager', 'Supervisor']) && $user->whatsapp);

            $nomorSampel = $formulir->sampel->kode_sample ?? '-';
            $customer = $formulir->sampel->customer ?? '-';
            $model = $formulir->sampel->model ?? '-';
            $size = $formulir->size ?? '-';
            $running_ke = $formulir->running_ke ?? '-';

            /* 'url' => route('tugas.produksi.edit', $this->deptTerlibatId), // Sesuaikan dengan nama route detail Anda */
            $url = route('tugas.produksi.edit', [
                'departemen_terlibat' => $nextDeptTerlibat->id,
            ]);
            $pesan2 = "Sampel baru {$nomorSampel} {$customer} {$model} {$size} run: {$running_ke} siap untuk diproses di {$namaSubDeptNext}";

            if ($penerimaNotif2->isNotEmpty()) {
                foreach ($penerimaNotif2 as $user) {
                    $user->notify(new SampelSiapDiproses($pesan2, $url, (int) $formulir->factory_id));
                }
            }

            if ($penerimaNotif->isNotEmpty()) {
                $pesan = "*Notifikasi SISAMSUL [{$formulir->factory->code}]*\n\n";
                $pesan .= "Ada sampel baru yang siap untuk diproses di bagian *{$namaSubDeptNext}*.\n";
                $pesan .= "• *Nomor Sampel:* {$nomorSampel}\n";
                $pesan .= "• *Customer:* {$customer}\n";
                $pesan .= "• *Model:* {$model}\n";
                $pesan .= "• *Size:* {$size}\n";
                $pesan .= "• *Running Ke:* {$running_ke}\n";

                $pesan .= "Mohon segera dicek dan diterima melalui sistem.\n\n";
                $pesan .= '_Pesan otomatis dari Sistem Monitoring Sample_';

                foreach ($penerimaNotif as $user) {
                    try {
                        $this->kirimWhatsApp($user->whatsapp, $pesan);
                    } catch (\Exception $e) {
                        \Log::error("Gagal kirim WA ke {$user->name} ({$user->roles->first()->name}): ".$e->getMessage());
                    }
                }
            }
        } else {
            // --- JIKA INI ADALAH DEPARTEMEN TERAKHIR ---
            // Kirim ke Bu Afrida (Penyetuju Akhir)
            // $buAfrida = User::find(2);
            //
            // if ($buAfrida) {
            //
            //     $nomorSampel = $formulir->sampel->kode_sample ?? '-';
            //     $customer = $formulir->sampel->customer ?? '-';
            //     $model = $formulir->sampel->model ?? '-';
            //     $size = $formulir->size ?? '-';
            //     $running_ke = $formulir->running_ke ?? '-';
            //
            //     $pesan = "*Notifikasi SISAMSUL*\n\n";
            //     $pesan .= "Ada sampel baru yang siap untuk disetujui";
            //     $pesan .= "• *Nomor Sampel:* {$nomorSampel}\n";
            //     $pesan .= "• *Customer:* {$customer}\n";
            //     $pesan .= "• *Model:* {$model}\n";
            //     $pesan .= "• *Size:* {$size}\n";
            //     $pesan .= "• *Running Ke:* {$running_ke}\n";
            //
            //     $pesan .= "_Pesan otomatis dari Sistem Monitoring Sample_";
            //
            //     $url = route('persetujuan.manager.show', [
            //         'formulir' => $formulir->id
            //     ]);
            //     $pesan2 = "Sampel baru {$nomorSampel} {$customer} {$model} {$size} run: {$running_ke} siap untuk disetujui";
            //     $buAfrida->notify(new SampelSiapDiproses($pesan2, $url, (int) $formulir->factory_id));
            //
            //     try {
            //
            //         // Pastikan nomor WhatsApp Bu Afrida sudah benar
            //         $this->kirimWhatsApp($buAfrida->whatsapp, $pesan);
            //     } catch (\Exception $e) {
            //         \Log::error("Gagal kirim WA Bu Afrida: " . $e->getMessage());
            //     }
            // }

            $fqcSupervisors = FactoryAccess::recipients((int) $formulir->factory_id, 'fqc_spv');

            if ($fqcSupervisors->isNotEmpty()) {

                $nomorSampel = $formulir->sampel->kode_sample ?? '-';
                $customer = $formulir->sampel->customer ?? '-';
                $model = $formulir->sampel->model ?? '-';
                $size = $formulir->size ?? '-';
                $running_ke = $formulir->running_ke ?? '-';

                $pesan = "*Notifikasi SISAMSUL [{$formulir->factory->code}]*\n\n";
                $pesan .= 'Ada sampel sudah diparafQC';
                $pesan .= "• *Nomor Sampel:* {$nomorSampel}\n";
                $pesan .= "• *Customer:* {$customer}\n";
                $pesan .= "• *Model:* {$model}\n";
                $pesan .= "• *Size:* {$size}\n";
                $pesan .= "• *Running Ke:* {$running_ke}\n";

                $pesan .= '_Pesan otomatis dari Sistem Monitoring Sample_';

                $url = route('tugas.produksi.edit', [
                    'departemen_terlibat' => $departemen_terlibat->id,
                ]);
                $pesan2 = "Sampel {$nomorSampel} {$customer} {$model} {$size} run: {$running_ke} sudah diparafQC {$departemen_terlibat->sub_departemen->nama}";

                foreach ($fqcSupervisors as $fqcSupervisor) {
                    $fqcSupervisor->notify(new SampelSiapDiproses($pesan2, $url, (int) $formulir->factory_id));
                    if ($fqcSupervisor->whatsapp) {
                        try {
                            $this->kirimWhatsApp($fqcSupervisor->whatsapp, $pesan);
                        } catch (\Exception $e) {
                            \Log::error("Gagal kirim WA ke {$fqcSupervisor->name}: ".$e->getMessage());
                        }
                    }
                }
            }

        }

        return redirect()->back()->with('success', 'Berhasil melakukan Paraf QC dan mengirim notifikasi ke Manager & Supervisor.');
    }

    /**
     * Helper function agar kode tidak duplikat
     */
    private function kirimWhatsApp($target, $pesan)
    {
        if (! config('services.wa_gateway.enabled')) {
            return null;
        }

        return Http::withoutVerifying()
            ->withBasicAuth(config('services.wa_gateway.username'), config('services.wa_gateway.password'))
            ->withHeaders(['X-Device-Id' => config('services.wa_gateway.device_id')])
            ->post(config('services.wa_gateway.url'), [
                'phone' => $target,
                'message' => $pesan,
            ]);
    }
}

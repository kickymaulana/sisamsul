<?php

namespace App\Http\Controllers;

use App\Models\FactoryAccess;
use App\Models\Formulir;
use App\Models\User;
use App\Notifications\SampelSiapDiproses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;

class PersetujuanManagerController extends Controller
{
    public function index(Request $request)
    {
        $list_persetujuan = Formulir::query()
            ->when(! $request->user()->hasRole('admin'), function ($query) use ($request) {
                $responsibilities = [];
                if ($request->user()->hasRole('QC Manager')) {
                    $responsibilities[] = 'qc_manager';
                }
                if ($request->user()->hasRole('Factory Manager')) {
                    $responsibilities[] = 'factory_manager';
                }

                $query->whereIn('factory_id', $request->user()->factoryAssignments()
                    ->whereIn('responsibility', $responsibilities)
                    ->select('factory_id'));
            })
            ->where('status', 'Proses')
            // Muat relasi sampel, pemeriksa, penyetuju, dan departemen_terlibat khusus FQC (id: 11)
            ->with(['factory:id,code,name', 'sampel', 'pemeriksa', 'penyetuju', 'departemen_terlibat' => function ($query) {
                $query->whereHas('sub_departemen', fn ($sub) => $sub->where('code', 'FQC'));
            }])
            ->when($request->search, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->whereHas('sampel', function ($q) use ($search) {
                        $q->where('kode_sample', 'like', "%{$search}%")
                            ->orWhere('customer', 'like', "%{$search}%");
                    });
                });
            })
            ->latest()
            ->paginate(10)
            ->withQueryString();

        // Map data untuk menyisipkan variabel status centang fqc_spv dan fqc_qc
        $list_persetujuan->through(function ($formulir) {
            $fqcDept = $formulir->departemen_terlibat->first();

            return [
                'id' => $formulir->id,
                'factory' => $formulir->factory,
                'sampel' => $formulir->sampel,
                'size' => $formulir->size,
                'running_ke' => $formulir->running_ke,
                'tanggal_permintaan' => $formulir->tanggal_permintaan,
                'status' => $formulir->status,
                'pemeriksa' => $formulir->pemeriksa,
                'penyetuju' => $formulir->penyetuju,
                'created_at' => $formulir->created_at,
                // Status paraf FQC
                'fqc_spv_checked' => $fqcDept ? ! is_null($fqcDept->paraf_spv) : false,
                'fqc_qc_checked' => $fqcDept ? ! is_null($fqcDept->paraf_qc) : false,
            ];
        });

        return Inertia::render('PersetujuanManager/Index', [
            'list_persetujuan' => $list_persetujuan,
            'filters' => $request->only(['search']),
        ]);
    }

    public function show(Formulir $formulir)
    {
        FactoryAccess::authorize((int) $formulir->factory_id);
        $formulir->load([
            'factory:id,code,name',
            'sampel',
            'pemeriksa',
            'penyetuju',
            'departemen_terlibat.sub_departemen',
            'departemen_terlibat.penerima',
            'departemen_terlibat.qcUser', // Relasi ke paraf_qc
            'departemen_terlibat.spvUser',  // Relasi ke paraf_spv
        ]);

        // Sorting berdasarkan urutan sub_departemen di level PHP Collection
        $sortedDepts = $formulir->departemen_terlibat->sortBy(function ($dept) {
            return $dept->sub_departemen->urutan ?? 999;
        })->values();

        // Timpa relasi departemen_terlibat dengan yang sudah urut
        $formulir->setRelation('departemen_terlibat', $sortedDepts);

        return Inertia::render('PersetujuanManager/Show', [
            'sampel' => $formulir->sampel,
            'formulir' => $formulir,
        ]);
    }

    public function parafPemeriksa(Formulir $formulir)
    {
        FactoryAccess::requireAssignment((int) $formulir->factory_id, 'qc_manager');
        abort_unless($formulir->status === 'Proses', 409);
        abort_if($formulir->diperiksa_oleh !== null, 409);
        // 1. Cek apakah user punya role QC Manager atau Admin
        if (! Auth::user()->hasAnyRole(['QC Manager', 'admin'])) {
            return back()->with('error', 'Akses ditolak.');
        }

        // 2. VALIDASI BARU: Cek apakah ada departemen terlibat yang belum selesai (paraf_spv atau tanggal_selesai masih NULL)
        $adaYangBelumSelesai = $formulir->departemen_terlibat()
            ->where(function ($query) {
                $query->whereNull('paraf_spv')
                    ->orWhereNull('tanggal_selesai');
            })->exists();

        if ($adaYangBelumSelesai) {
            return back()->with('error', 'Gagal! Masih ada sub-departemen yang belum menyelesaikan proses atau belum diparaf oleh SPV.');
        }

        // 3. Jika semua departemen sudah selesai, lanjutkan simpan paraf
        $formulir->update([
            'diperiksa_oleh' => Auth::id(),
        ]);

        // --- Logika kirim WhatsApp & Notifikasi tetap sama seperti sebelumnya ---
        $factoryManagers = FactoryAccess::recipients((int) $formulir->factory_id, 'factory_manager');

        if ($factoryManagers->isNotEmpty()) {
            $nomorSampel = $formulir->sampel->kode_sample ?? '-';
            $customer = $formulir->sampel->customer ?? '-';
            $model = $formulir->sampel->model ?? '-';
            $size = $formulir->size ?? '-';
            $running_ke = $formulir->running_ke ?? '-';

            $pesan = "*Notifikasi SISAMSUL [{$formulir->factory->code}]*\n\n";
            $pesan .= "Ada sampel baru yang siap untuk disetujui\n";
            $pesan .= "• *Nomor Sampel:* {$nomorSampel}\n";
            $pesan .= "• *Customer:* {$customer}\n";
            $pesan .= "• *Model:* {$model}\n";
            $pesan .= "• *Size:* {$size}\n";
            $pesan .= "• *Running Ke:* {$running_ke}\n\n";
            $pesan .= '_Pesan otomatis dari Sistem Monitoring Sample_';

            $url = route('persetujuan.manager.show', ['formulir' => $formulir->id]);
            $pesan2 = "Sampel baru {$nomorSampel} {$customer} {$model} {$size} run: {$running_ke} siap untuk disetujui";
            foreach ($factoryManagers as $factoryManager) {
                $factoryManager->notify(new SampelSiapDiproses($pesan2, $url, (int) $formulir->factory_id));
                if ($factoryManager->whatsapp) {
                    try {
                        $this->kirimWhatsApp($factoryManager->whatsapp, $pesan);
                    } catch (\Exception $e) {
                        \Log::error("Gagal kirim WA ke {$factoryManager->name}: ".$e->getMessage());
                    }
                }
            }
        }

        return back()->with('success', 'Dokumen berhasil diperiksa dan diteruskan ke Factory Manager.');
    }

    public function parafPenyetuju(Formulir $formulir)
    {
        FactoryAccess::requireAssignment((int) $formulir->factory_id, 'factory_manager');
        abort_unless($formulir->status === 'Proses', 409);
        abort_if($formulir->disetujui_oleh !== null, 409);
        // Cek apakah user punya role Factory Manager atau Admin
        if (! Auth::user()->hasAnyRole(['Factory Manager', 'admin'])) {
            return back()->with('error', 'Akses ditolak.');
        }

        // Pastikan QC sudah paraf duluan
        if (! $formulir->diperiksa_oleh) {
            return back()->with('error', 'Dokumen harus diperiksa QC Manager terlebih dahulu.');
        }

        $formulir->update([
            'disetujui_oleh' => Auth::id(),
            'status' => 'Selesai', // Update status formulir jadi Selesai
        ]);

        return back();
    }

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

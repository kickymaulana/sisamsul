<?php

namespace App\Http\Controllers;

use App\Models\Formulir;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MonitoringParafController extends Controller
{
    public function fqc(Request $request): Response
    {
        return $this->renderList($request, 'sarah', 'Belum Paraf Sarah');
    }

    public function fqcSpv(Request $request): Response
    {
        return $this->renderList($request, 'fqc_spv', 'Belum Paraf FQC');
    }

    public function afrida(Request $request): Response
    {
        return $this->renderList($request, 'afrida', 'Belum Paraf Bu Afrida');
    }

    public function parinton(Request $request): Response
    {
        return $this->renderList($request, 'parinton', 'Belum Paraf Pak Parinton');
    }

    private function renderList(Request $request, string $stage, string $title): Response
    {
        $query = Formulir::query()
            ->with([
                'factory:id,code,name',
                'sampel:id,kode_sample,customer,model',
                'departemen_terlibat' => function ($query) {
                    $query->whereHas('sub_departemen', fn ($sub) => $sub->where('code', 'FQC'))
                        ->with(['qcUser:id,name', 'spvUser:id,name']);
                },
            ])
            ->when($stage === 'sarah', function ($query) {
                $query->whereHas('departemen_terlibat', function ($query) {
                    $query->whereHas('sub_departemen', fn ($sub) => $sub->where('code', 'FQC'))
                        ->whereNotNull('paraf_spv')
                        ->whereNull('paraf_qc');
                });
            })
            ->when($stage === 'fqc_spv', function ($query) {
                $query->whereHas('departemen_terlibat', function ($query) {
                    $query->whereHas('sub_departemen', fn ($sub) => $sub->where('code', 'FQC'))
                        ->whereNotNull('paraf_qc')
                        ->whereNull('paraf_spv');
                });
            })
            ->when($stage === 'afrida', function ($query) {
                $query->whereNull('diperiksa_oleh')
                    ->whereHas('departemen_terlibat', function ($query) {
                        $query->whereHas('sub_departemen', fn ($sub) => $sub->where('code', 'FQC'))
                            ->whereNotNull('paraf_qc')
                            ->whereNotNull('paraf_spv');
                    });
            })
            ->when($stage === 'parinton', function ($query) {
                $query->whereNotNull('diperiksa_oleh')
                    ->whereNull('disetujui_oleh');
            })
            ->when($request->search, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->whereHas('sampel', function ($query) use ($search) {
                        $query->where('kode_sample', 'like', "%{$search}%")
                            ->orWhere('customer', 'like', "%{$search}%")
                            ->orWhere('model', 'like', "%{$search}%");
                    })->orWhere('status', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->paginate(10)
            ->withQueryString();

        $query->through(function (Formulir $formulir) {
            $fqc = $formulir->departemen_terlibat->first();

            return [
                'id' => $formulir->id,
                'factory' => $formulir->factory,
                'sampel' => $formulir->sampel,
                'size' => $formulir->size,
                'qty_sampel_kirim' => $formulir->qty_sampel_kirim,
                'running_ke' => $formulir->running_ke,
                'tanggal_permintaan' => $formulir->tanggal_permintaan,
                'status' => $formulir->status,
                'fqc_qc_name' => $fqc?->qcUser?->name,
                'fqc_spv_name' => $fqc?->spvUser?->name,
            ];
        });

        return Inertia::render('MonitoringParaf/Index', [
            'list_formulir' => $query,
            'filters' => $request->only(['search']),
            'stage' => $stage,
            'title' => $title,
        ]);
    }
}

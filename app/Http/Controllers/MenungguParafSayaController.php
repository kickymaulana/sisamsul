<?php

namespace App\Http\Controllers;

use App\Models\DepartemenTerlibat;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MenungguParafSayaController extends Controller
{
    public function index(Request $request): Response
    {
        $tugasList = DepartemenTerlibat::query()
            ->join('sub_departemen', 'departemen_terlibat.sub_departemen_id', '=', 'sub_departemen.id')
            ->join('formulirs', 'departemen_terlibat.formulir_id', '=', 'formulirs.id')
            ->join('samples', 'formulirs.sampel_id', '=', 'samples.id')
            ->select('departemen_terlibat.*')
            ->where('formulirs.status', 'Proses')
            ->where('departemen_terlibat.sub_departemen_id', 11)
            ->where('sub_departemen.departemen_id', $request->user()->departemen_id)
            ->whereNotNull('departemen_terlibat.tanggal_diterima')
            ->whereNotNull('departemen_terlibat.paraf_qc')
            ->whereNull('departemen_terlibat.paraf_spv')
            ->when($request->string('search')->toString(), function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('samples.kode_sample', 'like', "%{$search}%")
                        ->orWhere('samples.customer', 'like', "%{$search}%")
                        ->orWhere('samples.model', 'like', "%{$search}%");
                });
            })
            ->with([
                'formulir.sampel:id,kode_sample,customer,model',
                'qcUser:id,name',
            ])
            ->orderByDesc('departemen_terlibat.tanggal_diterima')
            ->orderByDesc('departemen_terlibat.id')
            ->paginate(10)
            ->withQueryString();

        return Inertia::render('MenungguParafSaya/Index', [
            'tugas_list' => $tugasList,
            'filters' => $request->only('search'),
        ]);
    }
}

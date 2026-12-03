<?php

namespace App\Http\Controllers;

use App\Models\DepartemenTerlibat;
use App\Models\FactoryAssignment;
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
            ->where('sub_departemen.code', 'FQC')
            ->whereExists(function ($query) use ($request) {
                $query->selectRaw('1')->from('factory_user')
                    ->whereColumn('factory_user.factory_id', 'departemen_terlibat.factory_id')
                    ->whereColumn('factory_user.departemen_id', 'sub_departemen.departemen_id')
                    ->where('factory_user.user_id', $request->user()->id);
            })
            ->whereExists(function ($query) use ($request) {
                $query->selectRaw('1')->from((new FactoryAssignment)->getTable())
                    ->whereColumn('factory_assignments.factory_id', 'departemen_terlibat.factory_id')
                    ->where('factory_assignments.responsibility', 'fqc_spv')
                    ->where('factory_assignments.user_id', $request->user()->id);
            })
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
                'formulir.factory:id,code,name',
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

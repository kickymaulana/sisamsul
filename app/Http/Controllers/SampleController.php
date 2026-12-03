<?php

namespace App\Http\Controllers;

use App\Models\Factory;
use App\Models\FactoryAccess;
use App\Models\Sample;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SampleController extends Controller
{
    public function index(Request $request): Response
    {
        $list_samples = Sample::query()
            ->with('factory:id,code,name')
            ->select('id', 'factory_id', 'kode_sample', 'diajukan_oleh', 'customer', 'model', 'created_at')
            // Logika pencarian berdasarkan kode atau customer
            ->when($request->search, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('kode_sample', 'like', "%{$search}%")
                        ->orWhere('customer', 'like', "%{$search}%")
                        ->orWhere('diajukan_oleh', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return Inertia::render('Sample/Index', [
            'list_samples' => $list_samples,
            'filters' => $request->only(['search']),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Sample/Create');
    }

    public function store(Request $request)
    {
        // 1. Validasi input sesuai kolom tabel samples
        $validated = $request->validate([
            'factory_id' => ['required', 'integer', Rule::in(FactoryAccess::ids())],
            'kode_sample' => ['required', 'string', 'max:255', Rule::unique('samples', 'kode_sample')->where('factory_id', $request->integer('factory_id'))],
            'diajukan_oleh' => 'required|string|max:255',
            'kepada' => 'required|string|max:255',
            'customer' => 'required|string|max:255',
            'model' => 'required|string|max:255',
            'spesifikasi' => 'required|string|max:255',
        ], [
            'kode_sample.unique' => 'Kode sample sudah digunakan.',
            'kode_sample.required' => 'Kode sample wajib diisi.',
        ]);

        // 2. Simpan data
        Sample::create([
            'factory_id' => $request->integer('factory_id'),
            'kode_sample' => $request->kode_sample,
            'diajukan_oleh' => $request->diajukan_oleh,
            'kepada' => $request->kepada,
            'customer' => $request->customer,
            'model' => $request->model,
            'spesifikasi' => $request->spesifikasi,
        ]);

        // 3. Redirect
        return redirect()
            ->route('samples.index')
            ->with('success', 'Data sample berhasil ditambahkan.');
    }

    public function show(Sample $sample): Response
    {
        // Jika Anda ingin melihat formulir apa saja yang terkait dengan sample ini:
        // $sample->load('formulirs');

        return Inertia::render('Sample/Show', [
            'sample' => [
                'id' => $sample->id,
                'factory' => $sample->factory()->first(['id', 'code', 'name']),
                'kode_sample' => $sample->kode_sample,
                'diajukan_oleh' => $sample->diajukan_oleh,
                'kepada' => $sample->kepada,
                'customer' => $sample->customer,
                'model' => $sample->model,
                'spesifikasi' => $sample->spesifikasi,
                'created_at' => $sample->created_at->format('Y-m-d H:i:s'),
                'updated_at' => $sample->updated_at->format('Y-m-d H:i:s'),
            ],
        ]);
    }

    public function edit(Sample $sample): Response
    {
        return Inertia::render('Sample/Edit', [
            'sample' => $sample,
            'factories' => Factory::whereIn('id', FactoryAccess::ids())->get(['id', 'code', 'name']),
        ]);
    }

    public function update(Request $request, Sample $sample)
    {
        // 1. Validasi sesuai kolom tabel samples
        $targetFactoryId = $request->integer('factory_id', (int) $sample->factory_id);
        $validated = $request->validate([
            'factory_id' => ['sometimes', 'integer', Rule::in(FactoryAccess::ids())],
            'kode_sample' => ['required', 'string', 'max:255', Rule::unique('samples', 'kode_sample')->where('factory_id', $targetFactoryId)->ignore($sample->id)],
            'diajukan_oleh' => 'required|string|max:255',
            'kepada' => 'required|string|max:255',
            'customer' => 'required|string|max:255',
            'model' => 'required|string|max:255',
            'spesifikasi' => 'required|string|max:255',
        ], [
            'kode_sample.unique' => 'Kode sample ini sudah digunakan.',
        ]);

        // 2. Update data
        DB::transaction(function () use ($sample, $validated, $targetFactoryId) {
            if ($targetFactoryId !== (int) $sample->factory_id) {
                $this->transferDraftSample($sample, $targetFactoryId);
            }
            unset($validated['factory_id']);
            $sample->update($validated);
        });

        // 3. Redirect ke halaman detail
        return redirect()
            ->route('samples.show', $sample->id)
            ->with('success', 'Data sample berhasil diperbarui.');
    }

    private function transferDraftSample(Sample $sample, int $targetFactoryId): void
    {
        Factory::findOrFail($targetFactoryId);
        FactoryAccess::authorize($targetFactoryId);
        $forms = $sample->formulir()->with('departemen_terlibat.sub_departemen')->lockForUpdate()->get();
        if ($forms->contains(fn ($form) => $form->status !== 'Draft')) {
            throw ValidationException::withMessages(['factory_id' => 'Pabrik terkunci karena formulir pernah diproses.']);
        }
        $invalidStage = $forms->flatMap->departemen_terlibat->contains(function ($task) use ($targetFactoryId) {
            return $task->sub_departemen->factory_id !== null && (int) $task->sub_departemen->factory_id !== $targetFactoryId;
        });
        if ($invalidStage) {
            throw ValidationException::withMessages(['factory_id' => 'Transfer ditolak. Alur Draft memakai sub-departemen khusus pabrik asal; ubah alur secara eksplisit terlebih dahulu.']);
        }

        foreach ($forms as $form) {
            $form->departemen_terlibat()->update(['factory_id' => $targetFactoryId]);
        }
        $sample->formulir()->update(['factory_id' => $targetFactoryId]);
        DB::table('samples')->where('id', $sample->id)->update(['factory_id' => $targetFactoryId]);
        $sample->factory_id = $targetFactoryId;
        $sample->syncOriginalAttribute('factory_id');
    }

    public function destroy(Sample $sample)
    {
        // Opsional: Cek apakah sample ini sudah digunakan di tabel formulir
        // if ($sample->formulirs()->count() > 0) {
        //     return back()->with('error', 'Data tidak bisa dihapus karena sudah memiliki riwayat formulir.');
        // }

        $sample->delete();

        return redirect()
            ->route('samples.index')
            ->with('success', 'Data sample berhasil dihapus.');
    }
}

<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Departemen;
use App\Models\FactoryAccess;
use App\Models\SubDepartemen;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class SubDepartemenController extends Controller
{
    public function index(Request $request)
    {
        $list_sub = SubDepartemen::query()
            ->with('departemen:id,nama')
            ->when($request->search, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('nama', 'like', "%{$search}%")
                        ->orWhereHas('departemen', function ($q) use ($search) {
                            $q->where('nama', 'like', "%{$search}%");
                        });
                });
            })
            ->orderBy('urutan')
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Master/SubDepartemen/Index', [
            'list_sub' => $list_sub,
            'filters' => $request->only(['search']),
        ]);
    }

    public function create()
    {
        return Inertia::render('Master/SubDepartemen/Create', [
            'departemens' => Departemen::select('id', 'nama')->when(! auth()->user()->hasRole('admin'), fn ($query) => $query->whereNotNull('factory_id'))->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validatedData($request);
        $parent = Departemen::findOrFail($data['departemen_id']);
        abort_unless($parent->canManage(), 403);

        SubDepartemen::create($data);

        return redirect()->route('sub.departemens.index')->with('success', 'Sub Departemen berhasil dibuat.');
    }

    public function show(SubDepartemen $subDepartemen)
    {
        $subDepartemen->load('departemen');
        $subDepartemen->setAttribute('can_manage', $subDepartemen->canManage());

        return Inertia::render('Master/SubDepartemen/Show', ['sub' => $subDepartemen]);
    }

    public function edit(SubDepartemen $subDepartemen)
    {
        abort_unless($subDepartemen->canManage(), 403);

        return Inertia::render('Master/SubDepartemen/Edit', [
            'sub' => $subDepartemen,
            'departemens' => Departemen::select('id', 'nama')->where('factory_id', $subDepartemen->factory_id)->get(),
        ]);
    }

    public function update(Request $request, SubDepartemen $subDepartemen)
    {
        abort_unless($subDepartemen->canManage(), 403);
        $data = $this->validatedData($request);
        $parent = Departemen::findOrFail($data['departemen_id']);
        abort_unless($parent->canManage(), 403);

        $subDepartemen->update($data);

        return redirect()->route('sub.departemens.index')->with('success', 'Sub Departemen diperbarui.');
    }

    public function destroy(SubDepartemen $subDepartemen)
    {
        abort_unless($subDepartemen->canManage(), 403);
        if ($subDepartemen->isUsed()) {
            return back()->with('error', 'Subdepartemen tidak bisa dihapus karena sudah digunakan dalam riwayat formulir di salah satu pabrik.');
        }

        $subDepartemen->delete();

        return redirect()->route('sub.departemens.index')->with('success', 'Sub Departemen dihapus.');
    }

    private function validatedData(Request $request): array
    {
        return $request->validate([
            'departemen_id' => ['required', Rule::exists('departemen', 'id')->where(fn ($query) => $query->whereIn('factory_id', FactoryAccess::ids())->orWhereNull('factory_id'))],
            'nama' => 'required|string|max:255',
            'urutan' => 'sometimes|required|integer|min:0',
        ]);
    }
}

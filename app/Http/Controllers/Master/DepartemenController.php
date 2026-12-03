<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Departemen;
use App\Models\FactoryAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DepartemenController extends Controller
{
    public function index(Request $request)
    {
        $list_departemen = Departemen::query()
            // Mengambil kolom yang diperlukan
            ->select('id', 'nama', 'factory_id', 'created_at')
            ->withCount(['factoryUsers as users_count' => function ($query) {
                $query->whereIn('factory_user.factory_id', FactoryAccess::ids());
            }])
            // Logika pencarian
            ->when($request->search, function ($query, $search) {
                $query->where('nama', 'like', "%{$search}%");
                // Jika ada kolom 'code', bisa ditambah: ->orWhere('code', 'like', "%{$search}%")
            })
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return Inertia::render('Master/Departemen/Index', [
            'list_departemen' => $list_departemen,
            'filters' => $request->only(['search']),
        ]);
    }

    public function create()
    {
        return Inertia::render('Master/Departemen/Create');
    }

    public function store(Request $request)
    {
        // 1. Validasi input
        $data = $request->validate([
            'nama' => 'required|string|max:255|unique:departemen,nama',
        ], [
            // Custom message agar lebih user-friendly
            'nama.unique' => 'Nama departemen sudah terdaftar.',
            'nama.required' => 'Nama departemen wajib diisi.',
        ]);

        // 2. Simpan data ke database
        // Pastikan nama modelnya 'Departemen' atau 'Department' sesuai yang kamu buat
        Departemen::create([
            'nama' => $request->nama,
        ]);

        // 3. Redirect kembali ke index dengan pesan sukses
        return redirect()
            ->route('departemens.index')
            ->with('success', 'Departemen baru berhasil ditambahkan.');
    }

    public function show(Departemen $departemen)
    {
        $departemen->load(['factoryUsers' => function ($query) {
            $query->whereIn('factory_user.factory_id', FactoryAccess::ids())
                ->select('users.id', 'users.name', 'users.username', 'users.email', 'users.departemen_id', 'users.whatsapp')
                ->with('roles:id,name');
        }]);

        return Inertia::render('Master/Departemen/Show', [
            'departemen' => [
                'id' => $departemen->id,
                'nama' => $departemen->nama,
                'factory_id' => $departemen->factory_id,
                'can_manage' => $departemen->canManage(),
                'created_at' => $departemen->created_at->format('Y-m-d H:i:s'),
                'updated_at' => $departemen->updated_at->format('Y-m-d H:i:s'),
                'users' => $departemen->factoryUsers,
            ],
        ]);
    }

    public function edit(Departemen $departemen)
    {
        abort_unless($departemen->canManage(), 403);

        return Inertia::render('Master/Departemen/Edit', [
            'departemen' => $departemen,
        ]);
    }

    public function update(Request $request, Departemen $departemen)
    {
        abort_unless($departemen->canManage(), 403);

        // 1. Validasi
        $data = $request->validate([
            // unique:nama_tabel,nama_kolom,id_yang_dikecualikan
            'nama' => [
                'required',
                'string',
                'max:255',
                'unique:departemen,nama,'.$departemen->id,
            ],
        ], [
            'nama.unique' => 'Nama departemen ini sudah digunakan.',
            'nama.required' => 'Nama departemen tidak boleh kosong.',
        ]);

        // 2. Update data
        $departemen->update([
            'nama' => $request->nama,
        ]);

        // 3. Redirect ke halaman show atau index
        return redirect()
            ->route('departemens.show', $departemen->id)
            ->with('success', 'Nama departemen berhasil diperbarui.');
    }

    public function destroy(Departemen $departemen)
    {
        abort_unless($departemen->canManage(), 403);

        if ($departemen->isUsed()) {
            return back()->with('error', 'Departemen tidak bisa dihapus karena sudah digunakan oleh subdepartemen atau anggota di salah satu pabrik.');
        }

        // 2. Hapus data
        $departemen->delete();

        // 3. Redirect
        return redirect()
            ->route('departemens.index')
            ->with('success', 'Departemen berhasil dihapus dari sistem.');
    }
}

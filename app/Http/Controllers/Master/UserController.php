<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Departemen;
use App\Models\Factory;
use App\Models\FactoryAccess;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $users = User::query()
            ->whereHas('factories', fn ($query) => $query->whereIn('factories.id', FactoryAccess::ids()))
            ->select('id', 'name', 'username', 'email', 'created_at', 'departemen_id')
            ->with(['departemen:id,nama'])
            ->with(['roles:id,name'])
            ->when($request->search, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->paginate(10)
            ->withQueryString(); // Sangat penting agar filter pencarian tidak hilang saat klik page 2

        return Inertia::render('Master/Users/Index', [
            'users' => $users,
            'filters' => $request->only(['search']), // Kirim balik input pencarian ke frontend
        ]);
    }

    public function create()
    {
        return Inertia::render('Master/Users/Create', [
            'departemens' => Departemen::select('id', 'nama')->orderBy('nama')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $factoryId = $this->singleFactoryId();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', Rule::unique('users', 'username')],
            'whatsapp' => ['required', 'string', 'regex:/^628[0-9]{7,12}$/', Rule::unique('users', 'whatsapp')],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')],
            'departemen_id' => ['required', 'integer', Rule::exists('departemen', 'id')->where(fn ($query) => $query->where('factory_id', $factoryId)->orWhereNull('factory_id'))],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        DB::transaction(function () use ($data, $factoryId) {
            $user = User::create([
                'name' => $data['name'],
                'username' => $data['username'],
                'whatsapp' => $data['whatsapp'],
                'email' => $data['email'],
                'departemen_id' => $data['departemen_id'],
                'password' => Hash::make($data['password']),
            ]);
            $user->factories()->attach($factoryId, ['departemen_id' => $data['departemen_id']]);
        });

        return redirect()->route('users.index')->with('success', 'User berhasil dibuat.');
    }

    public function show(User $user)
    {
        $this->authorizeFactoryUser($user);
        // Load relasi departemen
        $user->load('departemen');

        return Inertia::render('Master/Users/Show', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                // Ambil nama departemen jika ada, jika tidak tampilkan 'Tanpa Departemen'
                'departemen_nama' => $user->departemen->nama ?? 'Tanpa Departemen',
                'created_at' => $user->created_at->format('Y-m-d H:i:s'),
                'updated_at' => $user->updated_at->format('Y-m-d H:i:s'),
            ],
        ]);
    }

    public function edit(User $user)
    {
        $this->authorizeFactoryUser($user);

        return Inertia::render('Master/Users/Edit', [
            'user' => $user,
            'departemens' => Departemen::select('id', 'nama')->get(),
        ]);
    }

    public function update(Request $request, User $user)
    {
        $this->authorizeFactoryUser($user);
        $factoryId = $this->singleFactoryId();
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', 'unique:users,username,'.$user->id],
            'whatsapp' => ['required', 'string', 'regex:/^628[0-9]{7,12}$/', 'unique:users,whatsapp,'.$user->id],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'departemen_id' => ['nullable', Rule::exists('departemen', 'id')->where(fn ($query) => $query->where(function ($query) use ($factoryId) {
                $query->where('factory_id', $factoryId)->orWhereNull('factory_id');
            }))],
            'password' => ['nullable', 'confirmed', Password::defaults()],
        ], [
            // Custom message agar user tidak bingung dengan regex
            'whatsapp.regex' => 'Format nomor WhatsApp harus diawali dengan 628 diikuti 7–12 digit.',
        ]);

        // Update data dasar
        $user->name = $request->name;
        $user->username = $request->username;
        $user->whatsapp = $request->whatsapp;
        $user->email = $request->email;
        $user->departemen_id = $request->departemen_id;

        // Cek jika password diisi, baru kita update
        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
        }

        DB::transaction(function () use ($user, $request) {
            $user->save();
            $factoryId = $this->singleFactoryId();
            $user->factories()->updateExistingPivot($factoryId, ['departemen_id' => $request->departemen_id]);
        });

        return redirect()
            ->route('users.show', $user->id)
            ->with('success', 'Data user berhasil diperbarui.');
    }

    private function authorizeFactoryUser(User $user): void
    {
        abort_unless($user->factories()->whereIn('factories.id', FactoryAccess::ids())->exists(), 404);
        abort_if(! auth()->user()->hasRole('admin') && ($user->hasRole('admin') || $user->factories()->count() > 1), 403, 'Akun lintas pabrik hanya dapat dikelola admin.');
    }

    private function singleFactoryId(): int
    {
        $ids = FactoryAccess::ids();
        abort_unless(count($ids) === 1 && Factory::whereKey($ids[0])->exists(), 422, 'Pilih satu pabrik terlebih dahulu.');
        FactoryAccess::authorize($ids[0]);

        return $ids[0];
    }

    public function destroy(User $user)
    {
        $this->authorizeFactoryUser($user);
        $factoryId = $this->singleFactoryId();
        if (auth()->id() === $user->id) {
            return back()->with('error', 'Anda tidak dapat menghapus akses pabrik Anda sendiri.');
        }

        DB::transaction(function () use ($user, $factoryId) {
            $user->factoryAssignments()->where('factory_id', $factoryId)->delete();
            $user->factories()->detach($factoryId);
        });

        return redirect()
            ->route('users.index')
            ->with('success', 'Akses dan penugasan pengguna pada pabrik terpilih berhasil dihapus. Akun pengguna tetap tersimpan.');
    }
}

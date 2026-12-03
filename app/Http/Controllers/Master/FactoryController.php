<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Departemen;
use App\Models\Factory;
use App\Models\FactoryAccess;
use App\Models\FactoryAssignment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class FactoryController extends Controller
{
    public function index()
    {
        return Inertia::render('Master/Factories/Index', [
            'list_factories' => Factory::with(['users:id,name', 'assignments.user:id,name'])->get(),
            'list_users' => User::with('roles:id,name')->get(['id', 'name']),
            'departments' => Departemen::withoutGlobalScope('factory')->get(['id', 'nama', 'factory_id']),
            'responsibilities' => FactoryAssignment::RESPONSIBILITIES,
        ]);
    }

    public function store(Request $request)
    {
        Factory::create($request->validate([
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9_-]+$/', 'unique:factories,code'],
            'name' => ['required', 'string', 'max:255'],
        ]));

        return back()->with('success', 'Pabrik ditambahkan. Atur anggota dan penanggung jawab sebelum digunakan.');
    }

    public function switch(Request $request)
    {
        $data = $request->validate(['factory_id' => ['required', Rule::exists('factories', 'id')]]);
        $request->session()->put('factory_id', (int) $data['factory_id']);

        return redirect()->route('dashboard');
    }

    public function update(Request $request, Factory $factory)
    {
        FactoryAccess::authorize((int) $factory->id);

        $data = $request->validate([
            'members' => ['present', 'array'],
            'members.*.user_id' => ['required', 'integer', 'distinct', Rule::exists('users', 'id')],
            'members.*.departemen_id' => ['nullable', 'integer', Rule::exists('departemen', 'id')->where(fn ($query) => $query->where('factory_id', $factory->id)->orWhereNull('factory_id'))],
            'assignments' => ['present', 'array'],
            'assignments.*.user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'assignments.*.responsibility' => ['required', Rule::in(FactoryAssignment::RESPONSIBILITIES)],
        ]);
        DB::transaction(function () use ($factory, $data) {
            $members = collect($data['members'])->mapWithKeys(fn ($member) => [$member['user_id'] => ['departemen_id' => $member['departemen_id'] ?? null]])->all();
            $factory->users()->sync($members);
            $factory->assignments()->delete();
            foreach ($data['assignments'] as $assignment) {
                $factory->assignments()->create($assignment);
            }
        });

        return back()->with('success', 'Keanggotaan dan penanggung jawab pabrik disimpan.');
    }
}

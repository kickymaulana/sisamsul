<?php

namespace App\Models;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FactoryAccess
{
    public static function ids(): array
    {
        $user = auth()->user();
        if (! $user) {
            return [];
        }

        $allowed = $user->hasRole('admin')
            ? Factory::pluck('id')->all()
            : $user->factories()->pluck('factories.id')->all();
        $selected = request()->hasSession() ? request()->session()->get('factory_id') : null;
        $filter = request()->query('factory_id');
        if ($user->hasRole('admin')) {
            return $selected && in_array((int) $selected, $allowed, true) ? [(int) $selected] : [];
        }
        if ($filter !== null && $filter !== '') {
            return in_array((int) $filter, $allowed, true) ? [(int) $filter] : [];
        }

        return $allowed;
    }

    public static function authorize(int $factoryId): void
    {
        abort_unless(in_array($factoryId, self::ids(), true), 403, 'Pabrik tidak dapat diakses.');
        if (auth()->user()?->hasRole('admin') && ! request()->isMethodSafe()) {
            $submitted = request()->header('X-Factory-Id', request()->input('_factory_context'));
            abort_unless((int) $submitted === $factoryId, 409, 'Konteks pabrik berubah. Muat ulang halaman sebelum menyimpan.');
        }
    }

    public static function requireAssignment(int $factoryId, string $responsibility): void
    {
        self::authorize($factoryId);
        $user = auth()->user();
        abort_if(! $user || $user->hasRole('admin'), 403, 'Admin hanya memantau dan mengelola konfigurasi.');
        $role = match ($responsibility) {
            'qc' => 'Quality Control',
            'fqc_spv' => 'Supervisor',
            'qc_manager' => 'QC Manager',
            'factory_manager' => 'Factory Manager',
        };
        $configured = FactoryAssignment::where('factory_id', $factoryId)->where('responsibility', $responsibility)->exists();
        if (! $configured) {
            throw ValidationException::withMessages(['assignment' => 'Penanggung jawab pabrik belum dikonfigurasi. Minta admin membuka Konfigurasi Pabrik.']);
        }
        abort_unless($user->hasRole($role) && FactoryAssignment::where('factory_id', $factoryId)->where('responsibility', $responsibility)->where('user_id', $user->id)->exists(), 403);
    }

    public static function requireDepartment(DepartemenTerlibat $task): void
    {
        self::authorize((int) $task->factory_id);
        $user = auth()->user();
        abort_if(! $user || $user->hasRole('admin'), 403);
        abort_unless(DB::table('factory_user')->where('factory_id', $task->factory_id)->where('user_id', $user->id)->where('departemen_id', $task->sub_departemen->departemen_id)->exists(), 403);
    }

    public static function recipients(int $factoryId, string $responsibility)
    {
        return User::whereHas('factories', fn ($query) => $query->where('factories.id', $factoryId))
            ->whereHas('factoryAssignments', fn ($query) => $query->where('factory_id', $factoryId)->where('responsibility', $responsibility))
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', 'admin'))->get();
    }

    public static function departmentRecipients(int $factoryId, int $departmentId)
    {
        return User::whereHas('factories', fn ($query) => $query->where('factories.id', $factoryId)->where('factory_user.departemen_id', $departmentId))
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', 'admin'))->get();
    }

    public static function scopeNotifications($query)
    {
        $ids = self::ids();
        $legacyFactoryId = (int) Factory::where('code', 'DALU1')->value('id');

        return $query->where(function ($query) use ($ids, $legacyFactoryId) {
            $query->whereIn('data->factory_id', $ids);
            if (in_array($legacyFactoryId, $ids, true)) {
                $query->orWhereNull('data->factory_id');
            }
        });
    }
}

<?php

namespace App\Http\Middleware;

use App\Models\Factory;
use App\Models\FactoryAccess;
use Closure;
use Illuminate\Http\Request;

class EnsureFactoryContext
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user || $request->routeIs('logout', 'profile.*', 'factories.*', 'sso-applications.*')) {
            return $next($request);
        }
        if ($user->hasRole('admin') && ! $request->session()->has('factory_id')) {
            $request->session()->put('factory_id', Factory::where('code', 'DALU1')->value('id'));
        }
        abort_if(FactoryAccess::ids() === [], 403, 'Keanggotaan pabrik belum dikonfigurasi. Hubungi admin.');
        if ($user->hasRole('admin') && ! $request->isMethodSafe()) {
            FactoryAccess::authorize(FactoryAccess::ids()[0]);
        }

        return $next($request);
    }
}

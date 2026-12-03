<?php

namespace App\Http\Middleware;

use App\Models\Factory;
use App\Models\FactoryAccess;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user(),
                'roles' => $request->user() ? $request->user()->getRoleNames() : [],
                'unreadNotificationsCount' => $request->user()
                ? FactoryAccess::scopeNotifications($request->user()->unreadNotifications())->count()
                : 0,
            ],
            'factories' => fn () => ! $request->user() ? [] : ($request->user()->hasRole('admin')
                ? Factory::all(['id', 'code', 'name'])
                : $request->user()->factories()->get(['factories.id', 'code', 'name'])),
            'factory_context' => fn () => $request->session()->get('factory_id'),
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
            ],
        ];
    }
}

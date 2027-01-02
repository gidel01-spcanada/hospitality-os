<?php

namespace App\Http\Middleware;

use App\Support\CurrentTenant;
use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenantContext = app(CurrentTenant::class);
        try {
            $user = $request->user();
            $tenantId = $user && ! $user->isPlatformAdmin() ? $user->tenant_id : null;
            $fallback = false;
            if ($user
                && $user->canManageReservations()
                && ! $user->isPlatformAdmin()
                && ! $tenantId
                && config('platform.mode') === 'on_premise') {
                $tenantId = Tenant::query()->where('status', 'active')->orderBy('id')->value('id');
                $fallback = $tenantId !== null;
            }
            $tenantContext->set($tenantId, $fallback);

            if ($user && ! $user->isPlatformAdmin() && $tenantId && Tenant::query()->whereKey($tenantId)->value('status') === 'suspended') {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->withErrors(['email' => __('messages.errors.tenant_suspended')]);
            }

            return $next($request);
        } finally {
            $tenantContext->clear();
        }
    }
}

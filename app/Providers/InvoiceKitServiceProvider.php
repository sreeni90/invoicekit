<?php

namespace App\Providers;

use App\Enums\Role;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * InvoiceKit abilities. Members prepare customers, products and drafts;
 * managers send and issue documents, record payments and manage settings.
 * Each check reloads the membership, so a removed member loses access on
 * the next request.
 */
class InvoiceKitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $atLeast = fn (Role $role) => fn (User $user, Workspace $workspace) => $workspace->roleOf($user)?->atLeast($role) ?? false;

        Gate::define('billing.prepare', $atLeast(Role::Member));
        Gate::define('billing.manage', $atLeast(Role::Manager));

        RateLimiter::for('document-link', fn (Request $request) => Limit::perMinute(30)->by('document-link|'.$request->ip()));
    }
}

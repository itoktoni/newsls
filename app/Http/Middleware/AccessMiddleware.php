<?php

namespace App\Http\Middleware;

use App\Enums\RoleEnum;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AccessMiddleware
{
    protected array $abilityMap = [
        'getTable' => 'view',
        'getCreate' => 'save',
        'postCreate' => 'save',
        'getUpdate' => 'save',
        'postUpdate' => 'save',
        'postDelete' => 'delete',
        'postDeleteBulk' => 'delete',
    ];

    /**
     * Handle an incoming request.
     * Implement role-based access control based on RoleEnum.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! $user) {
            return redirect()->route('login');
        }

        $method = $request->route()->getActionMethod();
        $routeName = $request->route()->getName();

        // Route-based access control
        // Editors can only access content-entry routes
        // Admins and developers have full access
        if ($this->isBlueprintRoute($routeName)) {
            // Blueprint routes: content-type, custom-field, field-group
            if (in_array($user->role, ['user', 'editor'])) {
                abort(403, 'Unauthorized action. Admin access required for blueprint management.');
            }
        }

        // Report-only: role user hanya boleh halaman report kecuali invoice
        // (+ router dashboard yang mengarah ke report). RS yang boleh
        // diakses tetap dijaga pivot rs_dan_user via middleware rs.access.
        // Normalisasi ke string lowercase agar kebal format nilai role di DB.
        $role = strtolower(trim((string) ($user->role ?? '')));

        if ($role === 'user' && ! $this->isReportOnlyAllowed($routeName)) {
            abort(403, 'Akun report-only: hanya halaman report yang boleh diakses.');
        }

        // Role RS: hanya boleh melihat report (kecuali invoice internal).
        // Pengguna & Audit, CMS, Settings, Master Data, dan operasional
        // linen/transaksi/opname diblokir meski URL diakses langsung.
        if ($role === 'rs' && ! $this->isRsAllowed($routeName)) {
            abort(403, 'Akun RS: hanya halaman report yang boleh diakses.');
        }

        return $next($request);
    }

    /**
     * Halaman yang boleh dibuka role RS: allowlist user minus retur/rewash
     * (detail, rekap, summary) — sinkron dengan $rsPrintRoutes di menu-items.
     */
    private function isRsAllowed(?string $routeName): bool
    {
        // Dashboard RS tetap boleh (router dashboard role rs mengarah ke sini).
        if ($routeName === 'dashboard.rs') {
            return true;
        }

        if (! $this->isReportOnlyAllowed($routeName)) {
            return false;
        }

        $module = explode('.', (string) $routeName, 2)[0];

        return ! in_array($module, [
            'report-detail-retur',
            'report-detail-rewash',
            'report-rekap-retur',
            'report-rekap-rewash',
            'report-detail-pengiriman-retur',
            'report-detail-pengiriman-rewash',
            'report-summary-pengiriman-retur',
            'report-summary-pengiriman-rewash',
        ], true);
    }

    /**
     * Halaman yang boleh dibuka role user (report-only).
     * Allowlist print saja — sinkron dengan $userPrintRoutes di menu-items.blade.php.
     */
    private function isReportOnlyAllowed(?string $routeName): bool
    {
        // Closure tanpa nama (notifikasi/token user sendiri).
        if ($routeName === null) {
            return true;
        }

        // Router dashboard → redirect ke dashboard RS (home user & rs).
        if (in_array($routeName, ['dashboard', 'dashboard.rs'], true)) {
            return true;
        }

        // Profil sendiri tetap boleh.
        if (str_starts_with($routeName, 'profile.')
            || str_starts_with($routeName, 'appearance.')
            || str_starts_with($routeName, 'security.')) {
            return true;
        }

        $module = explode('.', $routeName, 2)[0];

        return in_array($module, [
            'report-data-linen',
            'report-detail-kotor',
            'report-detail-retur',
            'report-detail-rewash',
            'report-rekap-kotor',
            'report-rekap-bersih',
            'report-rekap-retur',
            'report-rekap-rewash',
            'report-detail-pengiriman-bersih',
            'report-detail-pengiriman-retur',
            'report-detail-pengiriman-rewash',
            'report-detail-pengiriman-linen-baru',
            'report-summary-pengiriman-bersih',
            'report-summary-pengiriman-retur',
            'report-summary-pengiriman-rewash',
            'report-summary-pengiriman-linen-baru',
            'report-rekap-opname',
            'report-opname-detail',
            'report-opname-summary',
            'report-opname-hilang',
            'report-summary-linen',
            'report-dropstock-bersih',
        ], true);
    }

    /**
     * Check if the route is a blueprint management route.
     */
    protected function isBlueprintRoute(?string $routeName): bool
    {
        if (! $routeName) {
            return false;
        }

        $blueprintRoutes = [
            'cms-type',
            'field',
            'section',
        ];

        foreach ($blueprintRoutes as $blueprint) {
            if (str_contains($routeName, $blueprint)) {
                return true;
            }
        }

        return false;
    }
}

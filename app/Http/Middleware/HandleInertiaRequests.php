<?php

namespace App\Http\Middleware;

use App\Models\Unidade;
use App\Models\User;
use App\Support\EnrollmentCheckService;
use App\Support\SellerPanelService;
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
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                    'unidades' => $user->isMaster()
                        ? []
                        : $user->unidades()->where('unidades.ativo', true)->get(['unidades.id', 'nome']),
                ] : null,
            ],
            // D-061: pendências das unidades do vendedor, mostradas no seletor.
            // D-065: matrículas aguardando conferência no Sponte (contador do menu).
            // Recursos ligados/desligados por configuração (config/visitas.php).
            'features' => [
                'leadClaim' => (bool) config('visitas.lead_claim'),
            ],
            'enrollmentChecks' => fn () => $user instanceof User
                ? app(EnrollmentCheckService::class)->openCount($user)
                : 0,
            'unitPendings' => fn () => $user instanceof User
                ? app(SellerPanelService::class)->pendingByUnit($user)
                : [],
            // D-060: unidades cujas planilhas sobrescrevem campos na sincronização.
            'sheetUnitIds' => fn () => $user instanceof User && config('services.google_sheets.import_enabled')
                ? Unidade::query()
                    ->where('ativo', true)
                    ->whereNotNull('planilha_google_id')
                    ->where('planilha_google_id', '!=', '')
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->values()
                    ->all()
                : [],
            'flash' => [
                'importReport' => fn () => $request->session()->get('import_report'),
                'success' => fn () => $request->session()->get('success'),
                'warning' => fn () => $request->session()->get('warning'),
            ],
        ];
    }
}

<?php

namespace Plugins\Analytics;

use App\Support\PrincipalDTO;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Analytics\app\Models\Analytic;
use Modules\Apps\app\Models\App;

class AnalyticsExportController extends Controller
{
    use AuthorizesRequests;

    /**
     * GET /api/apps/{app}/analytics/export?limit=1000
     *
     * MZ-2026-008: the export checked only that the plugin was enabled for the app, so any
     * principal `mozia.context` admitted -- an app user's session included -- read up to
     * 5000 of the app's analytics events. Enabling the plugin makes the route exist; it
     * grants nobody the data.
     *
     * The caller is authorized first, and the plugin state is only answered to a caller
     * who may read the app's analytics, so a refused caller cannot tell whether the plugin
     * is on.
     *
     *  - App users never read the app's analytics (the module routes refuse them too).
     *  - Keys: `mozia.app-auth` has already required `analytics.read` for this route
     *    (AppKeyCapabilityRegistry, per-key scopes included); Gate::before answers the
     *    ability below for a key from the same registry.
     *  - Dashboard members need the `analytics.read` role permission (AppPolicy).
     */
    public function export(Request $request, App $app)
    {
        $principal = $request->attributes->get('principal');

        if (! $principal instanceof PrincipalDTO || $principal->isAppUser()) {
            throw new AuthorizationException;
        }

        $this->authorize('viewAnalytics', $app);

        $plugin = $app->plugins()->where('plugin_id', 'analytics')->where('enabled', true)->first();
        if (! $plugin) {
            return response()->json([
                'success' => false,
                'message' => 'Analytics plugin not enabled.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $limit = min((int) $request->query('limit', 1000), 5000);
        $events = Analytic::query()->where('app_id', $app->id)->latest()->limit($limit)->get();

        return response()->json(['success' => true, 'data' => $events->toArray()]);
    }
}

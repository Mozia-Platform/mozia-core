<?php

namespace Plugins\Analytics;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Analytics\app\Models\Analytic;
use Modules\Apps\app\Models\App;

class AnalyticsExportController extends Controller
{
    public function export(Request $request, App $app)
    {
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

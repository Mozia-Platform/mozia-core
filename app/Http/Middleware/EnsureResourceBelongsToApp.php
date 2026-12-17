<?php

namespace App\Http\Middleware;

use App\Models\LifecycleHook;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use Closure;
use Illuminate\Http\Request;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Files\app\Models\File;
use Modules\Records\app\Models\Record;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ensures that route-model-bound resources (collection, record, file, webhook subscription,
 * webhook delivery) belong to the resolved {app} in the URL, preventing cross-app leakage.
 */
class EnsureResourceBelongsToApp
{
    public function handle(Request $request, Closure $next): Response
    {
        $app = $request->route('app');

        if (! $app instanceof App) {
            return $next($request);
        }

        $collection = $request->route('collection');
        if ($collection instanceof Collection && $collection->app_id !== $app->id) {
            abort(404, 'Resource not found.');
        }

        $record = $request->route('record');
        if ($record instanceof Record) {
            if ($record->app_id !== $app->id) {
                abort(404, 'Resource not found.');
            }

            if ($collection instanceof Collection && $record->collection_id !== $collection->id) {
                abort(404, 'Resource not found.');
            }
        }

        $file = $request->route('file');
        if ($file instanceof File && $file->app_id !== $app->id) {
            abort(404, 'Resource not found.');
        }

        $webhook = $request->route('webhook');
        if ($webhook instanceof WebhookSubscription && $webhook->app_id !== $app->id) {
            abort(404, 'Resource not found.');
        }

        $lifecycleHook = $request->route('lifecycleHook');
        if ($lifecycleHook instanceof LifecycleHook && $lifecycleHook->app_id !== $app->id) {
            abort(404, 'Resource not found.');
        }

        $delivery = $request->route('delivery');
        if ($delivery instanceof WebhookDelivery) {
            if ($delivery->app_id !== $app->id) {
                abort(404, 'Resource not found.');
            }

            if ($webhook instanceof WebhookSubscription && $delivery->subscription_id !== $webhook->id) {
                abort(404, 'Resource not found.');
            }
        }

        return $next($request);
    }
}

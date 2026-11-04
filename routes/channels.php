<?php

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Deliberately empty.
|
| Mozia authorizes realtime channels in `BroadcastAuthController`, against the
| subscription registry, the connection id and the credential -- not through
| `Broadcast::channel()` callbacks. The Laravel scaffold's
| `App.Models.User.{id}` channel was never referenced by anything in this
| application or any SDK.
|
| It was also actively harmful (PROD-02). `Broadcast::channel()` resolves the
| broadcaster when the route file is loaded, which is during boot -- so a
| deployment with `BROADCAST_CONNECTION=reverb` and an incomplete credential set
| (a missing `REVERB_APP_ID`, say) threw from the container before anything
| could run. Not just realtime: `php artisan serve` and even
| `php artisan mozia:deployment-check`, the command whose job is to diagnose
| exactly that misconfiguration. Removing the unused channel turns a total boot
| failure into a capability the deployment check can report on.
|
*/

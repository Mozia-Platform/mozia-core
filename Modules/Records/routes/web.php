<?php

use Illuminate\Support\Facades\Route;
use Modules\Records\app\Http\Controllers\RecordPageController;

// mozia.scope is what stops a {collection} from one app being rendered under another
// app's {app} segment. It was on the API group and not here, so the dashboard pages
// authorized `view` against the route's app -- satisfied by membership -- and then
// rendered whatever collection the id pointed at, in any app.
Route::middleware(['auth', 'verified', 'mozia.scope'])->group(function (): void {
    Route::get('/apps/{app}/collections/{collection}/records', [RecordPageController::class, 'index'])->name('records.index');
});

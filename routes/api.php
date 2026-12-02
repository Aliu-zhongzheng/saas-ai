<?php

use Illuminate\Support\Facades\Route;

/**
 * Pure API project — every versioned API is delegated to routes/api/v*.php.
 *
 * Laravel itself mounts this file under the /api prefix (see
 * bootstrap/app.php withRouting), so everything here is relative to /api.
 *
 * To ship v2 later:
 *   Route::prefix('v2')->name('v2.')->group(base_path('routes/api/v2.php'));
 */
Route::prefix('v1')->name('v1.')->group(function () {
    require base_path('routes/api/v1.php');
});

<?php

use App\Http\Controllers\StatusController;
use Illuminate\Foundation\Http\HealthCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/status', StatusController::class)->name('status');

Route::get('/up', static function (Request $request, HealthCheck $check) {
    // Serve Laravel's small JSON diagnostic without the default page's remote fonts.
    $request->headers->set('Accept', 'application/json');

    return $check($request);
});

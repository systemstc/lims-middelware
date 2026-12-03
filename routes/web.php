<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'message' => 'Single Window Interface for Facilitating Trade (SWIFT) - LIMS Integration Microservice',
        'pga'     => 'Textiles Committee (TC) / CBIC',
        'docs'    => '/api/health',
    ]);
});

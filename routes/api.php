<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::post('/preview/bot', [App\Http\Controllers\MainController::class, 'consult']);
Route::post('/bot', [App\Http\Controllers\ComplexController::class, 'consult']);
Route::get('/check', function () {
    $apiKey = config('services.gemini.api_key');
    $response = Http::get("https://generativelanguage.googleapis.com/v1beta/models?key={$apiKey}");

    return $response->json();
});
Route::get('/test', function () {
    return response()->json(['message' => 'API is working']);
});
Route::get('/kbli-data', [App\Http\Controllers\MainController::class, 'getDataKbli']);
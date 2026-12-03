<?php

use App\Http\Controllers\ReportController;
use App\Http\Middleware\AuthenticateReports;
use Illuminate\Support\Facades\Route;

Route::prefix('relatorios')->middleware(AuthenticateReports::class)->group(function (): void {
    Route::post('/consulta', [ReportController::class, 'search']);
    Route::post('/resumo', [ReportController::class, 'summary']);
});

<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\FileUploadController;

Route::prefix('files')->group(function () {

    Route::post('/', [FileUploadController::class, 'store']);

    Route::get('/', [FileUploadController::class, 'index']);

    Route::get('/{uuid}', [FileUploadController::class, 'show']);

    Route::get('/{uuid}/download', [FileUploadController::class, 'download']);

    Route::post('/{uuid}/retry', [FileUploadController::class, 'retry']);

});

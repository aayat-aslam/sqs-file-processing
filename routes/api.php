<?php

use App\Http\Controllers\FileUploadController;
use Illuminate\Support\Facades\Route;

Route::prefix('files')->group(function () {

    Route::post('/', [FileUploadController::class, 'store']);

    Route::get('/', [FileUploadController::class, 'index']);

    Route::get('/{uuid}', [FileUploadController::class, 'show']);

    Route::get('/{uuid}/download', [FileUploadController::class, 'download']);

    Route::get('/{uuid}/thumbnail', [FileUploadController::class, 'thumbnail'])->name('files.thumbnail');

    Route::post('/{uuid}/retry', [FileUploadController::class, 'retry']);

    Route::delete('/{uuid}', [FileUploadController::class, 'destroy']);

});

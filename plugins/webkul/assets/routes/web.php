<?php

use Illuminate\Support\Facades\Route;
use Webkul\Asset\Http\Controllers\AssetAttachmentController;

Route::middleware(['web', 'auth'])
    ->prefix('admin/assets/attachments')
    ->name('assets.attachments.')
    ->group(function (): void {
        Route::get('{type}/{id}/{index}', AssetAttachmentController::class)
            ->whereIn('type', ['document', 'movement'])
            ->whereNumber(['id', 'index'])
            ->name('show');
    });

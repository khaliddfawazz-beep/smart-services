<?php

use App\Http\Controllers\DepartmentHeadPasswordChangeController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware(['web', 'auth'])->prefix('admin')->group(function () {
    Route::get('/change-password', [DepartmentHeadPasswordChangeController::class, 'showForm'])
        ->name('filament.admin.password-change');

    Route::post('/change-password', [DepartmentHeadPasswordChangeController::class, 'update'])
        ->name('filament.admin.password-change.store');
});
Route::get('/login', function () {
    return redirect()->route('filament.admin.auth.login');
})->name('login');
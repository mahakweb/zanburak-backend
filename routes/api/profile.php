<?php

use Illuminate\Support\Facades\Route;

// Profile routes (public read endpoints)
Route::prefix('/@{username}')->as('api.profile.')->group(function () {
    Route::match(['get', 'post'], '/', [\App\Http\Controllers\Api\Profile\ProfileController::class, 'index'])->name('index');
    Route::match(['get', 'post'], '/about', [\App\Http\Controllers\Api\Profile\ProfileController::class, 'about'])->name('about');
    Route::match(['get', 'post'], '/discuss', [\App\Http\Controllers\Api\Profile\ProfileController::class, 'discuss'])->name('discuss');
    Route::match(['get', 'post'], '/discuss/answers', [\App\Http\Controllers\Api\Profile\ProfileController::class, 'answers'])->name('discuss.answers');
    Route::match(['get', 'post'], '/followers', [\App\Http\Controllers\Api\Profile\ProfileController::class, 'followers'])->name('followers');
    Route::match(['get', 'post'], '/followings', [\App\Http\Controllers\Api\Profile\ProfileController::class, 'followings'])->name('followings');
});



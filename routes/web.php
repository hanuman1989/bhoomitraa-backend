<?php

use App\Http\Controllers\SoilProblemController;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;

Route::get('/soil-problems', [SoilProblemController::class, 'index'])->middleware(SetLocale::class)->name('soil-problems.index');
Route::get('/fertilizers', [SoilProblemController::class, 'fertilizers'])->middleware(SetLocale::class)->name('fertilizers.index');

Route::get('/', function () {
    return view('welcome');
});

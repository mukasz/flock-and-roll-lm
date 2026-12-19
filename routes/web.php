<?php

use App\Http\Controllers\GameController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');
});

Route::middleware(['auth'])->group(function () {
    Route::livewire('lobby', 'pages::lobby')->name('lobby');
    Route::post('games', [GameController::class, 'store'])->name('games.store');
    Route::post('games/{game:code}/action', [GameController::class, 'action'])->name('games.action');
    Route::post('games/{game:code}/abandon', [GameController::class, 'abandon'])->name('games.abandon');
    Route::livewire('games/{game:code}', 'pages::games.show')->name('games.show');
});

require __DIR__.'/settings.php';

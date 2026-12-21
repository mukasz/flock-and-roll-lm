<?php

use App\Http\Controllers\GameController;
use App\Http\Controllers\HomeController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

Route::middleware(['auth'])->group(function () {
    Route::livewire('lobby', 'pages::lobby')->name('lobby');
    Route::post('games', [GameController::class, 'store'])->name('games.store');
    Route::get('games/join/{code}', [GameController::class, 'join'])->name('games.join');
    Route::post('games/{game:code}/start', [GameController::class, 'start'])->name('games.start');
    Route::post('games/{game:code}/action', [GameController::class, 'action'])->name('games.action');
    Route::post('games/{game:code}/abandon', [GameController::class, 'abandon'])->name('games.abandon');
    Route::livewire('games/{game:code}', 'pages::games.show')->name('games.show');
});

require __DIR__.'/settings.php';

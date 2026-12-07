<?php

use App\Http\Controllers\OpenPlay\OpenPlayAnnouncementController;
use App\Http\Controllers\OpenPlay\OpenPlayBoardController;
use App\Http\Controllers\OpenPlay\OpenPlayBracketController;
use App\Http\Controllers\OpenPlay\OpenPlayBracketMatchController;
use App\Http\Controllers\OpenPlay\OpenPlayController;
use App\Http\Controllers\OpenPlay\OpenPlayMatchController;
use App\Http\Controllers\OpenPlay\OpenPlayMatchingController;
use App\Http\Controllers\OpenPlay\OpenPlayRegistrationController;
use App\Http\Controllers\OpenPlay\OpenPlayStackController;
use App\Http\Controllers\OpenPlay\OpenPlayTargetScoreController;
use Illuminate\Support\Facades\Route;

Route::resource('open-play', OpenPlayController::class)->except(['show']);

Route::prefix('open-play/{open_play}')->name('open-play.')->group(function () {
    Route::get('manage', [OpenPlayController::class, 'manage'])->name('manage');
    Route::get('bracket-full', [OpenPlayController::class, 'bracketFull'])->name('bracket-full');
    Route::post('registrations', [OpenPlayRegistrationController::class, 'store'])->name('registrations.store');
    Route::post('registrations/walk-in', [OpenPlayRegistrationController::class, 'storeWalkIn'])->name('registrations.walk-in');
    Route::post('registrations/add-all', [OpenPlayRegistrationController::class, 'addAll'])->name('registrations.add-all');
    Route::post('registrations/pair-random', [OpenPlayRegistrationController::class, 'pairRandom'])->name('registrations.pair-random');
    Route::post('bracket/generate', [OpenPlayBracketController::class, 'generate'])->name('bracket.generate');
    Route::delete('bracket', [OpenPlayBracketController::class, 'reset'])->name('bracket.reset');
    Route::patch('bracket/visibility', [OpenPlayBracketController::class, 'updateVisibility'])->name('bracket.visibility.update');
    Route::post('bracket/matches', [OpenPlayBracketMatchController::class, 'store'])->name('bracket.matches.store');
    Route::patch('target-score', [OpenPlayTargetScoreController::class, 'update'])->name('target-score.update');

    // Paddle stacking. Scoped, so an entry or court from another session 404s.
    Route::post('stack', [OpenPlayStackController::class, 'store'])->name('stack.store');
    Route::post('stack/everyone', [OpenPlayStackController::class, 'storeEveryone'])->name('stack.everyone');
    Route::delete('stack/{stackEntry}', [OpenPlayStackController::class, 'destroy'])->scopeBindings()->name('stack.destroy');
    Route::patch('stack/{stackEntry}/hold', [OpenPlayStackController::class, 'hold'])->scopeBindings()->name('stack.hold');
    Route::put('stack/{stackEntry}/partner', [OpenPlayStackController::class, 'lockPartners'])->scopeBindings()->name('stack.partner.lock');
    Route::delete('stack/{stackEntry}/partner', [OpenPlayStackController::class, 'unlockPartners'])->scopeBindings()->name('stack.partner.unlock');
    Route::patch('players/{player}/level', [OpenPlayStackController::class, 'updateLevel'])->name('players.level.update');
    Route::post('courts/{resource}/finish', [OpenPlayStackController::class, 'finish'])->scopeBindings()->name('courts.finish');
    Route::patch('courts/{resource}/score', [OpenPlayStackController::class, 'score'])->scopeBindings()->name('courts.score');
    Route::post('courts/{resource}/call', [OpenPlayStackController::class, 'call'])->scopeBindings()->name('courts.call');
    Route::post('courts/{resource}/assign', [OpenPlayStackController::class, 'assign'])->scopeBindings()->name('courts.assign');
    Route::patch('stack-games/{stackGame}/result', [OpenPlayStackController::class, 'result'])->scopeBindings()->name('stack-games.result');
    Route::put('matching', [OpenPlayMatchingController::class, 'update'])->name('matching.update');
    Route::put('announcements', [OpenPlayAnnouncementController::class, 'update'])->name('announcements.update');
    Route::post('board/start', [OpenPlayBoardController::class, 'start'])->name('board.start');
    Route::post('board/last-games', [OpenPlayBoardController::class, 'lastGames'])->name('board.last-games');
    Route::post('board/end', [OpenPlayBoardController::class, 'end'])->name('board.end');
});

Route::delete('open-play-registrations/{registration}', [OpenPlayRegistrationController::class, 'destroy'])->name('open-play.registrations.destroy');
Route::patch('open-play-registrations/{registration}/payment', [OpenPlayRegistrationController::class, 'updatePayment'])->name('open-play.registrations.update-payment');
Route::patch('open-play-matches/{match}/score', [OpenPlayMatchController::class, 'updateScore'])->name('open-play.matches.update-score');
Route::patch('open-play-bracket-matches/{match}', [OpenPlayBracketMatchController::class, 'update'])->name('open-play.bracket-matches.update');
Route::delete('open-play-bracket-matches/{match}', [OpenPlayBracketMatchController::class, 'destroy'])->name('open-play.bracket-matches.destroy');

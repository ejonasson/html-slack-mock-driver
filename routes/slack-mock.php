<?php

use Ejonasson\SlackMock\Http\ConversationController;
use Illuminate\Support\Facades\Route;

// No middleware group: a click runs the app's own route inside this request, and a shared
// session or CSRF token would be replaced by that inner request.
Route::get('slack-mock', [ConversationController::class, 'show'])->name('slack-mock');
Route::post('slack-mock/click', [ConversationController::class, 'click'])->name('slack-mock.click');
Route::post('slack-mock/submit', [ConversationController::class, 'submit'])->name('slack-mock.submit');
Route::post('slack-mock/close', [ConversationController::class, 'close'])->name('slack-mock.close');

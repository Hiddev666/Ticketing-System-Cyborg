<?php

use App\Http\Controllers\TicketController;
use  App\Http\Controllers\ChatbotController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\KnowledgeBaseController;
use App\Http\Controllers\TicketCommentController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Require auth untuk semua route ticket
Route::middleware(['auth'])->group(function () {

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->name('dashboard');

Route::prefix('tickets')->name('tickets.')->group(function () {
    Route::get('/my', [TicketController::class, 'my'])->name('my');
    Route::get('/create', [TicketController::class, 'create'])->name('create');
    Route::post('/', [TicketController::class, 'store'])->name('store');
    Route::get('/', [TicketController::class, 'index'])->name('index');
    Route::get('/{ticket}', [TicketController::class, 'show'])->name('show');
    Route::put('/{ticket}', [TicketController::class, 'update'])->name('update');
    Route::delete('/{ticket}', [TicketController::class, 'destroy'])->name('destroy');
    Route::post('/{ticket}/messages', [TicketController::class, 'storeMessage']);
    Route::post('/bulk/assign', [TicketController::class, 'bulkAssign'])->name('bulk.assign');
    Route::post('/bulk/status', [TicketController::class, 'bulkStatus'])->name('bulk.status');
});

// Chatbot AI Routes
Route::prefix('chatbot')->name('chatbot.')->group(function () {
    Route::get('/logs', [ChatbotController::class, 'logs'])->name('logs');
    Route::post('/predict', [ChatbotController::class, 'predict'])->name('predict');
});

// Admin AI Training Routes
Route::prefix('admin')->group(function () {
    Route::post('/export-dataset', [KnowledgeBaseController::class, 'exportDataset']);
    Route::post('/train-model', [KnowledgeBaseController::class, 'trainModel']);
});

// Custom routes
        Route::post('/{ticket}/assign', [TicketController::class, 'assign'])
            ->name('assign')
            ->middleware('can:assign,ticket');

        Route::post('/{ticket}/status', [TicketController::class, 'updateStatus'])
            ->name('status.update')
            ->middleware('can:updateStatus,ticket');

        Route::get('/datatable', [TicketController::class, 'datatable'])
            ->name('datatable');

        // Comments
        Route::post('/{ticket}/comments', [TicketCommentController::class, 'store'])
            ->name('comments.store');

        Route::put('/comments/{comment}', [TicketCommentController::class, 'update'])
            ->name('comments.update');

        Route::delete('/comments/{comment}', [TicketCommentController::class, 'destroy'])
            ->name('comments.destroy');
    });


// API Routes (untuk SPA/Mobile App)
Route::middleware(['auth:api'])->prefix('api/v1')->group(function () {
    Route::apiResource('tickets', TicketApiControlller::class);
    Route::get('/tickets/{ticket}/comments', [CommentApiController::class, 'index']);
    Route::post('/tickets/{ticket}/comments', [CommentApiController::class, 'store']);
});

// Authentication Routes
require __DIR__.'/auth.php';
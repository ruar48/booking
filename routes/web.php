<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FaqController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\MessengerWebhookController;
use App\Http\Controllers\OpenPlay\OpenPlayDisplayController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymongoWebhookController;
use App\Http\Middleware\VerifyMessengerSignature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

Route::get('/', [HomeController::class, 'index'])->name('home');

// Public, like the home page: the terms and privacy notice have to be
// readable before anyone signs up or pays.
Route::get('/faq', FaqController::class)->name('faq');
Route::get('/terms', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('/privacy', [LegalController::class, 'privacy'])->name('legal.privacy');

// The live queue board: public and read-only, for the venue TV and players' phones.
Route::get('open-play/display', [OpenPlayDisplayController::class, 'show'])->name('open-play.display');
// Past matches are part of the display; kept for links already shared.
Route::redirect('open-play/display/history', '/open-play/display');

Route::post('webhooks/paymongo', [PaymongoWebhookController::class, 'handle'])->name('webhooks.paymongo');

Route::get('webhooks/messenger', [MessengerWebhookController::class, 'verify'])->name('webhooks.messenger.verify');
Route::post('webhooks/messenger', [MessengerWebhookController::class, 'handle'])
    ->middleware(VerifyMessengerSignature::class)
    ->name('webhooks.messenger');

// Channel-auth endpoint for the Pusher connection, with logging on top of the
// default Broadcast::auth() behaviour to make denied subscriptions debuggable.
Route::middleware(['auth'])->post('broadcasting/pusher/auth', function (Request $request) {
    try {
        $response = Broadcast::auth($request);

        Log::info('broadcasting.pusher.auth.success', [
            'user_id' => $request->user()?->id,
            'channel_name' => $request->input('channel_name'),
        ]);

        return $response;
    } catch (Throwable $e) {
        Log::warning('broadcasting.pusher.auth.denied', [
            'user_id' => $request->user()?->id,
            'channel_name' => $request->input('channel_name'),
            'exception' => $e::class,
            'status' => $e instanceof HttpExceptionInterface ? $e->getStatusCode() : null,
            'message' => $e->getMessage(),
        ]);

        throw $e;
    }
})->name('broadcasting.pusher.auth');

Route::get('/sitemap.xml', function () {
    return response()
        ->view('sitemap', ['urls' => [
            ['loc' => url('/'), 'changefreq' => 'daily', 'priority' => '1.0'],
            ['loc' => route('faq'), 'changefreq' => 'weekly', 'priority' => '0.6'],
            ['loc' => route('legal.terms'), 'changefreq' => 'yearly', 'priority' => '0.3'],
            ['loc' => route('legal.privacy'), 'changefreq' => 'yearly', 'priority' => '0.3'],
        ]])
        ->header('Content-Type', 'text/xml');
})->name('sitemap');

Route::get('/llms.txt', [HomeController::class, 'llms'])->name('llms');

Route::middleware(['auth', 'verified'])->group(function () {
    require __DIR__.'/bookings.php';
    require __DIR__.'/open-play-join.php';
    require __DIR__.'/rental-rent.php';
    require __DIR__.'/notifications.php';

    Route::middleware('venue.admin')->group(function () {
        Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

        Route::get('payments', [PaymentController::class, 'index'])->name('payments.index');
        Route::get('payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');
        Route::patch('payments/{payment}/mark-paid', [PaymentController::class, 'markPaid'])->name('payments.mark-paid');
        Route::patch('payments/{payment}/mark-refunded', [PaymentController::class, 'markRefunded'])->name('payments.mark-refunded');

        require __DIR__.'/players.php';
        require __DIR__.'/resources.php';
        require __DIR__.'/inventory.php';
        require __DIR__.'/pos.php';
        require __DIR__.'/rentals.php';
        require __DIR__.'/announcements.php';
        require __DIR__.'/coaches.php';
        require __DIR__.'/open-play.php';
        require __DIR__.'/admin.php';
    });
});

require __DIR__.'/settings.php';

// Unknown URLs go through the web middleware (session, auth, shared props)
// before 404ing, so the branded 404 page knows who the visitor is and can send
// them to the right place. Laravel always matches fallbacks last.
Route::fallback(fn () => abort(404));

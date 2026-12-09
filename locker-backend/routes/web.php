<?php

declare(strict_types=1);

use App\Http\Controllers\AuthController;
use App\Http\Controllers\LegalDocumentPageController;
use App\Http\Middleware\SetLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Public legal documents. These are the URLs for the app store listings.
Route::middleware([SetLocale::class, 'throttle:60,1'])
    ->controller(LegalDocumentPageController::class)
    ->group(function (): void {
        Route::get('/privacy-policy', 'privacyPolicy')->name('privacy-policy.page');
        Route::get('/terms-and-conditions', 'terms')->name('terms.page');
    });

Route::get('/reset-password', function (Request $request) {
    return view('auth.reset-password', [
        'email' => $request->string('email')->toString(),
        'token' => $request->string('token')->toString(),
    ]);
})->name('password.reset.form');

Route::get('/verify-email/{id}/{hash}', [AuthController::class, 'verifyEmailLink'])
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.verify.web');

Route::post('/reset-password', [AuthController::class, 'storeNewPassword'])
    ->middleware(['throttle:password-reset'])
    ->name('password.reset.web.store');

// The admin panel's `EN | DE` switcher links here; the locale is persisted in
// the session (plus a long-lived cookie so it survives session expiry) and
// applied on later requests by the panel's SetPanelLocale middleware.
Route::get('/locale/{locale}', function (string $locale) {
    abort_unless(in_array($locale, config('app.supported_locales', ['en']), true), 404);
    session()->put('locale', $locale);
    Cookie::queue(Cookie::forever('locale', $locale));

    return redirect()->back(fallback: '/admin')->enforceSameOrigin('/admin');
})->name('locale.switch');

// Legacy dual-panel locale URLs — permanent redirect to the single panel.
Route::get('/{locale}/admin/{path?}', function (Request $request, string $locale, ?string $path = null) {
    $target = '/admin'.($path !== null ? '/'.$path : '');
    $query = $request->server->get('QUERY_STRING');

    if (is_string($query) && $query !== '') {
        $target .= '?'.$query;
    }

    return redirect($target, 301)->enforceSameOrigin('/admin');
})
    ->where(['locale' => 'en|de', 'path' => '.*'])
    ->name('admin.legacy-locale.redirect');

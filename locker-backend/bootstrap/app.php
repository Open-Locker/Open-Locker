<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureVerifiedEmailApi;
use App\Http\Middleware\RequireAcceptedTerms;
use App\Http\Middleware\SetLocale;
use App\Models\Organization;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Mobile clients authenticate with a Sanctum bearer token, so the
    // private-channel handshake at /broadcasting/auth must use the token
    // guard rather than the default web/session guard.
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => ['auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: '*');
        // Resolve request locale from Accept-Language early so
        // localized API messages, web pages, and queued emails all match.
        $middleware->api(prepend: [SetLocale::class]);
        $middleware->redirectGuestsTo(function (Request $request): ?string {
            if ($request->is('api/*')) {
                return null;
            }

            return route('filament.admin.auth.login');
        });
        $middleware->alias([
            'verified.api' => EnsureVerifiedEmailApi::class,
            'terms.accepted' => RequireAcceptedTerms::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => __('Unauthenticated'),
                ], 401);
            }

            return null;
        });

        // Panel URLs from before tenancy (ADR-0067) have no organization slug,
        // so Filament reads the page name as a slug and finds nothing. Send
        // them to the same page in the default organization.
        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            $segments = explode('/', $request->path());

            if (! $request->isMethod('GET') || $segments[0] !== 'admin' || count($segments) < 2) {
                return null;
            }

            if (Organization::query()->where('slug', $segments[1])->exists()
                || ! Organization::query()->where('slug', Organization::DEFAULT_SLUG)->exists()) {
                return null;
            }

            $query = $request->getQueryString();

            return redirect('/admin/'.Organization::DEFAULT_SLUG.'/'.implode('/', array_slice($segments, 1)).($query !== null ? '?'.$query : ''));
        });
    })->create();

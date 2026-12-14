<?php

use App\Http\Middleware\EncryptCookies;
use App\Http\Middleware\EnforceActiveAccount;
use App\Http\Middleware\EnforceVerifiedEmail;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HardenHttpResponses;
use App\Http\Middleware\ResolveGuestRecommendationProfile;
use Illuminate\Cookie\Middleware\EncryptCookies as FrameworkEncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(HardenHttpResponses::class);

        $middleware->web(
            replace: [
                FrameworkEncryptCookies::class => EncryptCookies::class,
            ],
            append: [
                ResolveGuestRecommendationProfile::class,
                EnforceActiveAccount::class,
                EnforceVerifiedEmail::class,
                HandleAppearance::class,
                HandleInertiaRequests::class,
                AddLinkHeadersForPreloadedAssets::class,
            ],
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['code', 'verification_token']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->routeIs('chatbot.store') || $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            if ($request->routeIs('chatbot.store', 'api.v1.chatbot.store')) {
                $response->headers->set('Cache-Control', 'no-store, private');
            }

            return $response;
        });
    })->create();

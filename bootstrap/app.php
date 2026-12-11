<?php

use App\Http\Middleware\EnsureCompanyBound;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetCurrentCompany;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            HandleAppearance::class,
            SetCurrentCompany::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // The tenant MUST be bound before route-model binding runs, otherwise the
        // company scope is inert while {model} params are resolved and records from
        // any company can be loaded by id (cross-tenant IDOR). Force SetCurrentCompany
        // to sort immediately before SubstituteBindings (it already runs after auth
        // and session, which precede bindings in the priority list).
        $middleware->prependToPriorityList(SubstituteBindings::class, SetCurrentCompany::class);
        // A login with no company is turned away right after the tenant is resolved
        // and before any {model} is loaded (the scope would be inert for it).
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureCompanyBound::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // A form left open past the session lifetime fails the CSRF check (419).
        // Instead of a dead-end "Page Expired" screen, send the user back to the
        // page with a plain message — the reloaded page carries a fresh token, so
        // saving again just works. 303 makes the browser follow with a GET even
        // when the expired request was a PUT/PATCH/DELETE (no resubmit loop).
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            if ($response->getStatusCode() === 419 && ! $request->expectsJson()) {
                $message = 'Page kaafi der khula raha, is liye save nahi hua — ek dafa check kar ke dobara save karein.';

                // 'error' shows as a toast inside the app; 'status' shows on the login page.
                return back(303)->with('error', $message)->with('status', $message);
            }

            return $response;
        });
    })->create();

<?php

use App\Http\Middleware\EnsureCompanyBound;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetCurrentCompany;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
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
            // A password change (own, or reset by the admin) signs the login out on
            // every OTHER device / "yaad rakhein" cookie on its next click.
            AuthenticateSession::class,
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

        // A save sent after the login timed out (form left open for hours, or
        // logged out in another tab) is turned away by 'auth'. Say so on the login
        // page — otherwise the user lands there with no clue the entry was lost —
        // and return them to the same screen after login. Only a page on THIS site
        // is remembered for that (a forged cross-site post must never turn the
        // login into a redirect to someone else's page).
        $sessionGone = 'Login ka waqt khatam ho gaya tha, is liye pichla kaam save nahi hua — login kar ke woh entry dobara karein.';
        $ownPrevious = function (Request $request): ?string {
            $previous = url()->previous();

            return parse_url($previous, PHP_URL_HOST) === $request->getHost() ? $previous : null;
        };
        $toLogin = function (Request $request, int $status, ?string $message) use ($ownPrevious) {
            if ($message !== null && ($back = $ownPrevious($request))) {
                $request->session()->put('url.intended', $back);
            }
            $redirect = redirect()->route('login', [], $status);

            return $message !== null ? $redirect->with('status', $message) : $redirect;
        };

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($sessionGone, $toLogin) {
            if ($request->isMethod('GET') || $request->expectsJson()) {
                return null; // normal handling: plain redirect to login / JSON 401
            }

            // Logging out when already logged out: nothing was lost, say nothing.
            return $toLogin($request, 302, $request->routeIs('logout') ? null : $sessionGone);
        });

        // A form left open past the session lifetime can also fail the CSRF check
        // (419) on browsers that don't send Sec-Fetch-Site. Instead of a dead-end
        // "Page Expired" screen (303 so the browser follows with a GET even for
        // PUT/PATCH/DELETE — no resubmit loop):
        //  - logged in: back to the page with a toast; the reloaded page carries a
        //    fresh token, so saving again just works;
        //  - logged out, on a login / password page: back to that page to retry;
        //  - logged out, logging out: just the login page;
        //  - logged out elsewhere: the login page, saying the entry was not saved.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) use ($sessionGone, $toLogin, $ownPrevious) {
            if ($response->getStatusCode() !== 419 || $request->expectsJson()) {
                return $response;
            }

            if ($request->user()) {
                return back(303)->with('error', 'Page kaafi der khula raha, is liye save nahi hua — ek dafa check kar ke dobara save karein.');
            }

            if ($request->routeIs('logout')) {
                return $toLogin($request, 303, null);
            }

            $back = $ownPrevious($request);
            $path = $back ? (string) parse_url($back, PHP_URL_PATH) : '';
            if ($back && (in_array($path, ['/login', '/forgot-password', '/two-factor-challenge'], true) || str_starts_with($path, '/reset-password'))) {
                return redirect()->to($back, 303)->with('status', 'Page kaafi der khula raha — ek dafa dobara koshish karein.');
            }

            return $toLogin($request, 303, $sessionGone);
        });
    })->create();

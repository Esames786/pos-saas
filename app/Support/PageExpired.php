<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * PAGE-EXPIRED-1 (malik, 11 Dec: "login to hojata hai lekin session ka error aata hai"): a stale security token (419)
 * is not a dead end. Prod 10–11 Dec: 25 of 133 sign-ins answered "Page Expired", 17 of them a SECOND press after the
 * first had already signed the user in. Plan: docs/plans/page-expired-2026-12-11.md.
 *
 *  - Login form, already signed in (the second press) → the dashboard.
 *  - Login form, not signed in (page open longer than the session) → back to the login page, plain message, email kept.
 *  - Website checkout → the session's current token, so the order page can send the SAME order once more (its order
 *    key makes a repeat one order).
 *
 * Every other 419 → null: Laravel's normal answer.
 */
final class PageExpired
{
    public static function respond(Throwable $e, Request $request): mixed
    {
        if (! $e instanceof HttpExceptionInterface || $e->getStatusCode() !== 419 || ! $request->hasSession()) {
            return null;
        }

        if ($request->routeIs('tenant.login.post', 'central.login.post')) {
            $guard = app()->bound('tenant') ? 'tenant' : 'central';
            if (auth($guard)->check()) {
                return redirect('/dashboard');
            }

            return redirect('/login')
                ->withErrors(['email' => __('auth.page_expired')])
                ->withInput($request->only('email'));
        }

        // Both doors to the same checkout: the POS subdomain's /order page and the restaurant's own domain (where nearly
        // every real order comes from).
        if ($request->routeIs('website.order.checkout', 'website.domain.checkout')) {
            return response()->json([
                'message' => 'This page was open for a long time. Please tap Place order again.',
                'token' => $request->session()->token(),
            ], 419);
        }

        return null;
    }
}

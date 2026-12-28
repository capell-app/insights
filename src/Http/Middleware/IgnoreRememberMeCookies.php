<?php

declare(strict_types=1);

namespace Capell\Insights\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The tracker posts to its routes from pages a visitor only reads, and they run without a session.
 * Asking such a request for its user, as the rate limiter does, would follow a "remember me" cookie
 * and sign the person in again, with a sign-in event, each time. Without the cookie the request
 * belongs to nobody, so it is limited by address like every other visitor's.
 */
final class IgnoreRememberMeCookies
{
    /** The start of the name Laravel's session guards give the cookie, whatever the guard is called. */
    private const string COOKIE_PREFIX = 'remember_';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        foreach ($request->cookies->keys() as $name) {
            if (str_starts_with((string) $name, self::COOKIE_PREFIX)) {
                $request->cookies->remove((string) $name);
            }
        }

        return $next($request);
    }
}

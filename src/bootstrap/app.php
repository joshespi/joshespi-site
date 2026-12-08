<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Only the nginx sidecar may set X-Forwarded-For. Trusting "*" would let
        // any visitor forge request()->ip() and mint unlimited rate-limit buckets
        // for the intake form. Private ranges cover the compose bridge network
        // whatever subnet Docker hands it; php-fpm's port is never published, so
        // nothing outside the network can reach it directly. nginx passes its own
        // peer as REMOTE_ADDR (so this check sees a private address) and pins
        // X-Forwarded-For to the realip-resolved client, so a forged one never
        // gets this far.
        $middleware->trustProxies(at: [
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
        ]);

        // The only login on this site is the admin's, so send guests there
        // rather than to a route named "login" that doesn't exist.
        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        $middleware->redirectUsersTo(fn () => route('admin.intakes.index'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();

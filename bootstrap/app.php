<?php

use App\Http\Middleware\CheckCoordinatorCampus;
use App\Http\Middleware\CheckPageAccess;
use App\Http\Middleware\CheckPermissions;
use App\Http\Middleware\HandleInertiaRequests;
use App\Support\DuplicateNames;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Preserve contact-number whitespace so validation rejects it rather than silently trimming it.
        $middleware->trimStrings(except: ['phone', 'contact_no']);
        $middleware->web(append: [
            CheckCoordinatorCampus::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
        $middleware->alias([
            'role' => CheckPageAccess::class,
            'permission' => CheckPermissions::class,
        ]);
        $middleware->trustProxies(at: '*');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function ($response) {
            if ($response->getStatusCode() === 419) {
                return response()->json([
                    'message' => 'Your session expired. Reload the page and sign in again before retrying.',
                ], 419);
            }

            return $response;
        });
        $exceptions->render(function (UniqueConstraintViolationException $exception, Request $request) {
            $field = DuplicateNames::constraintField($exception->getMessage());
            if ($field === null) {
                report($exception);
                $message = str_contains($exception->getMessage(), '_pkey')
                    ? 'The database could not assign a new ID. Please contact support.'
                    : 'A record with these values already exists. Reload the page before trying again.';
                if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                    return response()->json(['message' => $message], str_contains($exception->getMessage(), '_pkey') ? 500 : 409);
                }

                return redirect()->back()->with('flash', [
                    'status' => 'error', 'title' => 'Unable to save', 'message' => $message,
                ]);
            }
            $message = $field === 'slug'
                ? 'This slug already exists. Please enter a different slug.'
                : 'This name already exists. Please enter a different name.';
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
            }

            return redirect()->back()->withErrors([$field => $message]);
        });
    })->create();

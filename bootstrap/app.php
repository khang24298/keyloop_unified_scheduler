<?php

use App\Exceptions\SlotUnavailableException;
use App\Http\Middleware\EnsureJsonResponse;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\SanitizeRequestInput;
use App\Services\Domain\Scheduling\AppointmentLogger;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->api(prepend: [
            EnsureJsonResponse::class,
            SanitizeRequestInput::class,
        ]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Custom domain exception
        $exceptions->render(function (SlotUnavailableException $e, $request) {
            app(AppointmentLogger::class)->slotConflict(
                dealershipUuid: $request->input('dealership_uuid', ''),
                serviceTypeUuid: $request->input('service_type_uuid', ''),
                requestedStart: $request->input('scheduled_start_at', ''),
                conflictType: str_contains($e->getMessage(), 'bay') ? 'bay' : 'technician',
            );

            return response()->json([
                'type' => 'https://api.keyloop.com/errors/slot-unavailable',
                'title' => 'Slot Unavailable',
                'status' => 409,
                'detail' => $e->getMessage(),
            ], 409);
        });

        // Invalid state transitions (e.g. confirm non-pending, cancel terminal)
        $exceptions->render(function (\InvalidArgumentException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'type' => 'https://api.keyloop.com/errors/invalid-state',
                    'title' => 'Invalid State Transition',
                    'status' => 422,
                    'detail' => $e->getMessage(),
                ], 422);
            }
        });

        // Model not found
        $exceptions->render(function (ModelNotFoundException $e) {
            return response()->json([
                'type' => 'https://api.keyloop.com/errors/not-found',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'The requested resource was not found.',
            ], 404);
        });

        // Validation errors
        $exceptions->render(function (ValidationException $e) {
            return response()->json([
                'type' => 'https://api.keyloop.com/errors/validation',
                'title' => 'Validation Error',
                'status' => 422,
                'detail' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        });

        // Route not found (404)
        $exceptions->render(function (NotFoundHttpException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'type' => 'https://api.keyloop.com/errors/not-found',
                    'title' => 'Not Found',
                    'status' => 404,
                    'detail' => 'The requested endpoint was not found.',
                ], 404);
            }
        });

        // Authentication required (401) - Laravel's AuthenticationException
        $exceptions->render(function (AuthenticationException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'type' => 'https://api.keyloop.com/errors/unauthorized',
                    'title' => 'Unauthorized',
                    'status' => 401,
                    'detail' => 'Authentication is required to access this resource.',
                ], 401);
            }
        });

        // Unauthorized (401) - Symfony's UnauthorizedHttpException
        $exceptions->render(function (UnauthorizedHttpException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'type' => 'https://api.keyloop.com/errors/unauthorized',
                    'title' => 'Unauthorized',
                    'status' => 401,
                    'detail' => 'Authentication is required to access this resource.',
                ], 401);
            }
        });

        // Forbidden (403)
        $exceptions->render(function (AccessDeniedHttpException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'type' => 'https://api.keyloop.com/errors/forbidden',
                    'title' => 'Forbidden',
                    'status' => 403,
                    'detail' => $e->getMessage() ?: 'You do not have permission to access this resource.',
                ], 403);
            }
        });

        // Method not allowed (405)
        $exceptions->render(function (MethodNotAllowedHttpException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'type' => 'https://api.keyloop.com/errors/method-not-allowed',
                    'title' => 'Method Not Allowed',
                    'status' => 405,
                    'detail' => 'The HTTP method is not allowed for this endpoint.',
                ], 405);
            }
        });

        // Generic exception fallback (500)
        $exceptions->render(function (Throwable $e, $request) {
            // Only for API routes
            if ($request->is('api/*')) {
                $statusCode = method_exists($e, 'getStatusCode') ? $e->getStatusCode() : 500;

                $response = [
                    'type' => "https://api.keyloop.com/errors/http-{$statusCode}",
                    'title' => $statusCode === 500 ? 'Internal Server Error' : 'Error',
                    'status' => $statusCode,
                    'detail' => config('app.debug') ? $e->getMessage() : 'An unexpected error occurred.',
                ];

                // Add debug info only in debug mode
                if (config('app.debug')) {
                    $response['debug'] = [
                        'exception' => get_class($e),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                        'trace' => $e->getTraceAsString(),
                    ];
                }

                return response()->json($response, $statusCode);
            }

            // Let Laravel handle non-API routes
            return null;
        });
    })->create();

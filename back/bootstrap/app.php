<?php

use App\Bootstrap\LoadModeEnvironmentFile;
use App\Http\Middleware\ClientCredentialsAuth;
use App\Http\Middleware\EnsureSetupNotCompleted;
use App\Http\Middleware\HandleDynamicCors;
use App\Http\Middleware\IsAdmin;
use App\Http\Middleware\JwtAuth;
use App\Http\Middleware\RefreshToken;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ThrottleLoginAttempts;
use App\Http\Middleware\ThrottleRefreshToken;
use App\Http\Middleware\ThrottleRequests;
use App\Http\Middleware\ThrottleTokenEndpoint;
use App\Http\Middleware\VerifyDpopProof;
use App\Support\ApiError;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->replace(HandleCors::class, HandleDynamicCors::class);
        $middleware->alias([
            'admin' => IsAdmin::class,
            'jwt.auth' => JwtAuth::class,
            'dpop' => VerifyDpopProof::class,
            'client.credentials' => ClientCredentialsAuth::class,
            'setup.not_completed' => EnsureSetupNotCompleted::class,
            'refresh.token' => RefreshToken::class,
            'throttle.login' => ThrottleLoginAttempts::class,
            'throttle.refresh' => ThrottleRefreshToken::class,
            'throttle.token' => ThrottleTokenEndpoint::class,
            'throttle' => ThrottleRequests::class,
        ]);

        $middleware->append(SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every API validation failure carries a stable machine-readable code
        // per field (`error_details`), on top of the existing `errors` map.
        // See odd/tasks/api-error-contract-codes.md.
        $exceptions->render(function (ValidationException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $validator = $e->validator;

            return response()->json([
                'message' => $e->getMessage(),
                'errors' => $validator->errors()->messages(),
                'error_details' => ApiError::buildErrorDetails($validator),
            ], 422);
        });
    })->create();

// The framework switches the env file on its own when the process exports an
// `APP_ENV` that names another file (`<file of the mode>.<APP_ENV>`). Under
// this model the local variants are reported and never read, so the switch is
// replaced by the bootstrapper of the project: the file that Laravel loads is
// the file of the mode, and only that one.
$app->bind(LoadEnvironmentVariables::class, LoadModeEnvironmentFile::class);

require_once __DIR__.'/env-port.php';
require_once __DIR__.'/env-mode.php';

// The port of the backend is resolved BEFORE Laravel loads any env file: the
// value published here is already in the environment when Laravel reads the
// file of the mode, and Laravel does not overwrite a variable that is already
// set. So the file of the mode decides the port. See bootstrap/env-port.php
// for the whole precedence.
$resolvedPort = sso_apply_env_port();

if (
    PHP_SAPI === 'cli'
    && $resolvedPort !== null
    && in_array('serve', $_SERVER['argv'] ?? [], true)
    && ! sso_env_port_has_explicit_option($_SERVER['argv'] ?? [])
) {
    fwrite(STDERR, sprintf(
        "backend-port: the backend port is %s (from %s)\n",
        $resolvedPort['port'],
        $resolvedPort['origin']
    ));
}

// The mode of the backend decides the env file that Laravel reads: the file
// of the mode (`back/.env.development`, `back/.env.production`,
// `back/.env.testing`) is the ONLY file that decides. The generic file
// (`back/.env`) and the local variants are read only to report what they
// hold, and the report names the file of the mode where each declaration
// belongs. The one exception is a missing file of the mode: the generic file
// decides then, so a server that still carries it keeps serving. See
// bootstrap/env-mode.php for the whole model.
$envMode = sso_apply_env_mode();

if (! is_file($envMode['mode_file'])) {
    $message = sprintf(
        "backend-env: the env file of the mode %s does not exist (%s). %s",
        $envMode['mode'],
        $envMode['mode_file'],
        $envMode['fallback']
            ? sprintf('The generic file (%s) decides until it does.', $envMode['file'])
            : sprintf(
                'Copy %s to %s and declare the variables there.',
                $envMode['mode_file'].'.example',
                $envMode['mode_file']
            )
    );

    // A web request has no STDERR: the report goes to the log of the
    // application instead of crashing the request with an undefined constant.
    if (defined('STDERR')) {
        fwrite(STDERR, $message."\n");
    } else {
        error_log($message);
    }
}

$app->loadEnvironmentFrom(basename($envMode['file']));

// The report of the ignored declarations: the CLI says which declarations of
// the generic file and of the local variants do not apply, and the file of
// the mode where each one belongs.
if (PHP_SAPI === 'cli') {
    foreach (sso_env_ignored_report($envMode['ignored'], ['mode' => $envMode['mode']]) as $line) {
        fwrite(STDERR, $line."\n");
    }
}

return $app;

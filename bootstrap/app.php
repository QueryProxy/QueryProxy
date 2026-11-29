<?php

use App\Http\Controllers\MetricsController;
use App\Http\Middleware\AuthenticateScimToken;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureMigrationsEnabled;
use App\Http\Middleware\EnsureTeamRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ThrottleFailedApiAuthentication;
use App\Http\Middleware\VerifySlackSignature;
use App\Http\Middleware\VerifyTeamsHmac;
use App\Services\Scim\ScimException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // /metrics (ADR-022) is registered outside the web group on purpose:
            // a scrape carries no session or CSRF token and must not create a
            // session row. It authenticates itself (token or IP allowlist), and
            // the throttle keeps a wrong-token guess from being a free oracle.
            Route::get('/metrics', MetricsController::class)
                ->middleware('throttle:120,1')
                ->name('metrics');

            // SCIM 2.0 (ADR-026) is outside the web group too: a provisioning
            // client has no session or CSRF token and authenticates with a SCIM
            // token. The paths answer 404 until QUERYPROXY_SCIM_ENABLED is set.
            Route::prefix('scim/v2')
                ->name('scim.')
                ->middleware(AuthenticateScimToken::class)
                ->group(base_path('routes/scim.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The app may sit behind a TLS-terminating reverse proxy (docker-compose
        // publishes plain HTTP), but no proxy is trusted by default: trusting
        // every proxy let any client forge X-Forwarded-For, which handed out
        // unlimited login/2FA attempts (the throttle keys are per-IP) and forged
        // the audit trail's client IP. The trusted list comes from TRUSTED_PROXIES
        // and is applied in AppServiceProvider::boot() — this callback runs while
        // the kernel is being resolved, before .env is loaded, so env() is empty here.
        //
        // The header mask deliberately drops X-Forwarded-Host — a forged host
        // rewrote password-reset links in outgoing mail. Laravel's default also
        // lists HEADER_X_FORWARDED_AWS_ELB, which in Symfony is only an alias for
        // FOR|PROTO|PORT; spelling the four headers out leaves it behind.
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_PREFIX,
        );

        // Second layer against host-header poisoning: only APP_URL's host (and its
        // www. sibling) may set the request host, so absolute URLs — signed routes,
        // password-reset mails — always point at this installation. The closure is
        // evaluated per request by TrustHosts::hosts(), so — unlike the body of this
        // callback — it sees the loaded configuration and environment. An empty or
        // unparsable APP_URL with no TRUSTED_HOSTS yields an empty list, which Symfony
        // reads as "no restriction", keeping a half-configured install bootable. Laravel
        // skips this middleware entirely in the local environment and under tests.
        //
        // An installation may legitimately answer to more than one name (a separate
        // internal hostname, a second domain). TRUSTED_HOSTS is a comma-separated list
        // of extra hostnames that are added to — never replace — APP_URL's host. It is
        // empty by default, so the default posture is unchanged. This does not weaken
        // the X-Forwarded-Host decision above: that header stays out of the trusted
        // mask, and every name listed here still has to survive Symfony's own
        // getHost() check against these patterns.
        $middleware->trustHosts(at: function (): array {
            /** @var array<int, string> $hostnames */
            $hostnames = [];

            $host = parse_url((string) config('app.url'), PHP_URL_HOST);

            if (is_string($host) && $host !== '') {
                $bare = preg_replace('/^www\./i', '', $host);

                $hostnames[] = $bare;
                $hostnames[] = 'www.'.$bare;
            }

            foreach ((array) config('queryproxy.trusted_hosts', []) as $extra) {
                // A stray comma or a typo must not take the installation down, so
                // anything that is not a plausible hostname is dropped in silence.
                $extra = trim($extra);

                if ($extra !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $extra) === 1) {
                    $hostnames[] = $extra;
                }
            }

            return array_map(
                static fn (string $hostname): string => '^'.preg_quote($hostname).'$',
                array_values(array_unique($hostnames)),
            );
        }, subdomains: false);

        // AuthenticateSession ends a user's other sessions when their
        // password changes; SecurityHeaders adds the baseline response headers.
        $middleware->web(append: [
            AuthenticateSession::class,
            EnsureUserIsActive::class,
            SecurityHeaders::class,
        ]);

        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'role' => EnsureTeamRole::class,
            'migrations.enabled' => EnsureMigrationsEnabled::class,
            '2fa.required' => RequireTwoFactor::class,
            'slack.signature' => VerifySlackSignature::class,
            'teams.hmac' => VerifyTeamsHmac::class,
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);

        // Laravel sorts these by priority and runs authentication before anything
        // that is not listed, so without this the 401s the API answers would never
        // reach the middleware that counts them (ADR-024 rate limit).
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: ThrottleFailedApiAuthentication::class,
        );

        $middleware->validateCsrfTokens(except: [
            'webhooks/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A SCIM client expects its errors as SCIM Error messages (RFC 7644
        // section 3.12), including the router's own 404 and 405.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($request->is('scim/*')) {
                return ScimException::response(
                    $e->getStatusCode(),
                    Response::$statusTexts[$e->getStatusCode()] ?? 'Request failed.',
                    null,
                    $e->getHeaders(),
                );
            }
        });

        // Anything else that goes wrong under /scim answers in the same shape,
        // without leaking the cause (it is still reported).
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('scim/*')) {
                return null;
            }

            if ($e instanceof ValidationException) {
                return ScimException::response(400, 'The request is not valid.', 'invalidValue');
            }

            return ScimException::response(500, 'The server could not process the request.');
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

<?php

namespace App\Services\Demo;

use App\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Drives the application's own routes in-process, as a logged-in user, the
 * way the feature tests do: every record the demo builder makes goes through
 * the same controller, validation, services and observers as a record typed
 * on the screen, so its job, storage rows, postings and numbering are real.
 *
 * The clock is set to the step's moment (Carbon test-now), so "today" inside
 * the request is the scenario's date, and created_at follows it.
 *
 * A step that the application refuses (validation error, an error flash, a
 * 4xx / 5xx) throws DemoStepFailed with what the screen would have shown.
 */
final class DemoClient
{
    private User $user;

    /** Steps a role was refused (403) and the administrator did instead: label => count. */
    public array $fallbacks = [];

    public function __construct(User $user, private ?User $admin = null)
    {
        $this->user = $user;

        // CSRF only protects a browser session; these requests never leave the
        // process (the feature tests switch it off the same way).
        app()->instance(\App\Http\Middleware\VerifyCsrfToken::class, new class {
            public function handle($request, \Closure $next)
            {
                return $next($request);
            }
        });
    }

    public function as(User $user): self
    {
        $this->user = $user;

        return $this;
    }

    public function user(): User
    {
        return $this->user;
    }

    /** A screen form post (HTML): redirects are success, flashed errors are failure. */
    public function post(string $route, array $data = [], array $params = [], string $method = 'POST'): Response
    {
        return $this->send($method, route($route, $params), $data, json: false);
    }

    public function patch(string $route, array $data = [], array $params = []): Response
    {
        return $this->post($route, $data, $params, 'PATCH');
    }

    /** An AJAX call (the screen's fetch): returns the decoded JSON. */
    public function json(string $route, array $data = [], array $params = [], string $method = 'POST'): array
    {
        $response = $this->send($method, route($route, $params), $data, json: true);

        return json_decode($response->getContent(), true) ?? [];
    }

    private function send(string $method, string $url, array $data, bool $json, ?User $as = null): Response
    {
        $as ??= $this->user;
        $auth = app('auth');
        $auth->shouldUse('web');
        $auth->guard('web')->setUser($as);

        $request = Request::create($url, $method, $data, [], [], array_filter([
            'HTTP_ACCEPT'           => $json ? 'application/json' : 'text/html',
            'HTTP_X_REQUESTED_WITH' => $json ? 'XMLHttpRequest' : null,
            'HTTP_REFERER'          => url('/'),
        ]));

        $kernel   = app(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        // Terminating callbacks (NotificationService queues its notifications
        // that way) run at the end of a request and are never cleared: under
        // php-fpm each request has a fresh app. Here every request shares one,
        // so without this each later request would run them all again.
        (function () {
            $this->terminatingCallbacks = [];
        })->call(app());

        $session = $request->hasSession() ? $request->session() : null;
        $errors  = $session?->get('errors');
        $flash   = $session?->get('error');
        $status  = $response->getStatusCode();

        // The demo's roles may not hold every permission: the administrator
        // does what a role is refused, and the run reports it.
        if ($status === 403 && $this->admin && $as->id !== $this->admin->id) {
            $k = $method . ' ' . preg_replace('/\d+/', '{id}', (string) parse_url($url, PHP_URL_PATH)) . ' (' . $as->role . ')';
            $this->fallbacks[$k] = ($this->fallbacks[$k] ?? 0) + 1;

            return $this->send($method, $url, $data, $json, $this->admin);
        }

        if ($status >= 400 || ($errors && $errors->any()) || $flash) {
            $detail = $errors && $errors->any()
                ? implode(' | ', $errors->all())
                : ($flash ?: $this->bodyMessage($response));
            throw new DemoStepFailed(sprintf('%s %s at %s as %s: HTTP %d: %s',
                $method, parse_url($url, PHP_URL_PATH), Carbon::now()->format('Y-m-d H:i'), $as->name, $status, $detail));
        }

        return $response;
    }

    private function bodyMessage(Response $response): string
    {
        $body = (string) $response->getContent();
        $json = json_decode($body, true);
        if (is_array($json)) {
            return (string) ($json['message'] ?? json_encode($json['errors'] ?? $json));
        }
        if (preg_match('/<title>(.*?)<\/title>/s', $body, $m)) {
            return trim($m[1]);
        }

        return mb_substr(strip_tags($body), 0, 300);
    }
}

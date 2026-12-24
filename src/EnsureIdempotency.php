<?php

declare(strict_types=1);

namespace AliMirzaei\Idempotency;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class EnsureIdempotency
{
    public function __construct(private readonly KeyStore $keys, private readonly Repository $config) {}

    /** Use "idempotent" to require the header, or "idempotent:optional" to allow requests without it. */
    public function handle(Request $request, Closure $next, string $mode = 'required'): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $header = (string) $this->config->get('idempotency.header');
        $key = (string) $request->headers->get($header, '');

        if ($key === '') {
            return $mode === 'optional' ? $next($request) : $this->problem(400, "The {$header} header is required.");
        }

        if (strlen($key) > (int) $this->config->get('idempotency.max_key_length')) {
            return $this->problem(400, "The {$header} header is too long.");
        }

        $id = hash('sha256', $this->caller($request)."\0".$key);
        $claim = $this->keys->claim($id, $this->fingerprint($request), (int) $this->config->get('idempotency.lock_seconds'));

        return match ($claim->result) {
            ClaimResult::Acquired => $this->run($request, $next, $id, $claim->owner),
            ClaimResult::Replay => new HttpResponse($claim->body, $claim->status, [...$claim->headers, 'Idempotent-Replayed' => 'true']),
            ClaimResult::InProgress => $this->problem(409, 'A request with this key is still running.', ['Retry-After' => '1']),
            ClaimResult::DifferentRequest => $this->problem(422, 'This key was already used for a different request.'),
        };
    }

    private function run(Request $request, Closure $next, string $id, string $owner): Response
    {
        try {
            /** @var Response $response */
            $response = $next($request);
        } catch (Throwable $e) {
            $this->keys->release($id, $owner);

            throw $e;
        }

        $body = $response->getContent();

        // Server errors stay retryable. Streamed responses have no body to store.
        if ($response->isServerError() || $body === false) {
            $this->keys->release($id, $owner);

            return $response;
        }

        $headers = [];
        foreach ((array) $this->config->get('idempotency.replay_headers') as $name) {
            $value = $response->headers->get((string) $name);
            if ($value !== null) {
                $headers[(string) $name] = $value;
            }
        }

        $this->keys->complete($id, $owner, $response->getStatusCode(), $headers, $body, (int) $this->config->get('idempotency.ttl_seconds'));

        return $response;
    }

    /** Keys are private to each user, so one user can never read another user's response. */
    private function caller(Request $request): string
    {
        $user = $request->user();

        return $user === null ? 'guest:'.$request->ip() : $user::class.':'.$user->getAuthIdentifier();
    }

    private function fingerprint(Request $request): string
    {
        return hash('sha256', implode("\0", [
            $request->getMethod(),
            $request->getRequestUri(),
            $request->getContent(),
        ]));
    }

    /** @param array<string, string> $headers */
    private function problem(int $status, string $message, array $headers = []): JsonResponse
    {
        return new JsonResponse(['message' => $message], $status, $headers);
    }
}

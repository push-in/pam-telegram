<?php

declare(strict_types=1);

namespace Pam\Telegram\Tests\Support;

use Pam\Telegram\Exception\TransportException;
use Pam\Telegram\Transport\Response;
use Pam\Telegram\Transport\Transport;

final class FakeTransport implements Transport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string, timeout: float}> */
    public array $requests = [];
    /** @var list<Response|TransportException|\Closure(): Response> */
    private array $queue = [];

    /** Queue a successful Bot API result. */
    public function ok(mixed $result = true): self
    {
        $this->queue[] = new Response(200, (string) json_encode(['ok' => true, 'result' => $result]));

        return $this;
    }

    /** @param array<string, mixed> $parameters */
    public function error(int $code, string $description, array $parameters = []): self
    {
        $this->queue[] = new Response($code, (string) json_encode([
            'ok' => false,
            'error_code' => $code,
            'description' => $description,
            'parameters' => $parameters,
        ]));

        return $this;
    }

    public function raw(Response|TransportException $response): self
    {
        $this->queue[] = $response;

        return $this;
    }

    /**
     * Queue a callback that runs while the request is in flight (to send a signal, for example) and returns the response.
     *
     * @param \Closure(): Response $callback
     */
    public function during(\Closure $callback): self
    {
        $this->queue[] = $callback;

        return $this;
    }

    public function request(string $method, string $url, array $headers, string $body, float $timeout, int $maxResponseBytes): Response
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body', 'timeout');
        $next = array_shift($this->queue) ?? new Response(200, '{"ok":true,"result":true}');
        if ($next instanceof TransportException) {
            throw $next;
        }
        if ($next instanceof \Closure) {
            return $next();
        }

        return $next;
    }

    /** Bot API method of request $index (negative counts from the end). */
    public function method(int $index = -1): string
    {
        $request = $this->requests[$index < 0 ? count($this->requests) + $index : $index];

        return basename($request['url']);
    }

    /** @return array<string, mixed> JSON params of request $index. */
    public function params(int $index = -1): array
    {
        $request = $this->requests[$index < 0 ? count($this->requests) + $index : $index];
        $params = json_decode($request['body'], true);

        /** @var array<string, mixed> */
        return is_array($params) ? $params : [];
    }

    /** @return list<string> */
    public function methods(): array
    {
        return array_map(static fn (array $request): string => basename($request['url']), $this->requests);
    }
}

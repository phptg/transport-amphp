<?php

declare(strict_types=1);

namespace Phptg\TransportAmphp\Tests\Support;

use Amp\ByteStream\ReadableStream;
use Amp\Cancellation;
use Amp\Http\Client\ApplicationInterceptor;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Closure;
use LogicException;

/**
 * Interceptor that does not send the request anywhere, but records it and answers with a response created by the
 * given closure. It allows inspecting the request built by the transport. {@see self::ok()} and
 * {@see self::respondingWith()} create interceptors answering with a ready response.
 */
final class FakeInterceptor implements ApplicationInterceptor
{
    public ?Request $request = null;
    public ?Cancellation $cancellation = null;
    public ?Response $response = null;

    /**
     * @param Closure(Request): Response $responder Creates the response to the intercepted request.
     */
    public function __construct(private readonly Closure $responder) {}

    /**
     * Creates an interceptor answering with `200 OK` and the `{"ok":true}` JSON body, i.e. a successful API response.
     */
    public static function ok(): self
    {
        return self::respondingWith(200, '{"ok":true}');
    }

    /**
     * @param ReadableStream|string|null $body The body of the response, `null` for an empty one.
     */
    public static function respondingWith(int $status, ReadableStream|string|null $body = null): self
    {
        return new self(static fn(Request $request): Response => new Response('1.1', $status, null, [], $body, $request));
    }

    public function request(Request $request, Cancellation $cancellation, DelegateHttpClient $httpClient): Response
    {
        $this->request = $request;
        $this->cancellation = $cancellation;
        return $this->response = ($this->responder)($request);
    }

    /**
     * Returns the request recorded by the last call, i.e. the request sent by the transport.
     */
    public function sentRequest(): Request
    {
        return $this->request ?? throw new LogicException('The transport has not sent any request.');
    }
}

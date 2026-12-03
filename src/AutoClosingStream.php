<?php

declare(strict_types=1);

namespace Phptg\TransportAmphp;

use Amp\Cancellation;
use Amp\ByteStream\ReadableStream;

/**
 * A readable stream that closes the underlying stream as soon as the latter has been read to the end.
 *
 * A stream is closed by its consumer, but a consumer that drops a finished stream without closing it, as
 * {@see \Amp\ByteStream\ReadableStreamChain} does with its parts, keeps the resources of the stream occupied until
 * the stream object is destroyed. For a file of {@see \Amp\File} it means an open file handle, so it is released
 * here as soon as the file has been read.
 *
 * @implements \IteratorAggregate<int, string>
 *
 * @internal
 */
final readonly class AutoClosingStream implements ReadableStream, \IteratorAggregate
{
    public function __construct(
        private ReadableStream $stream,
    ) {}

    public function read(?Cancellation $cancellation = null): ?string
    {
        $chunk = $this->stream->read($cancellation);

        if ($chunk === null) {
            $this->stream->close();
        }

        return $chunk;
    }

    public function close(): void
    {
        $this->stream->close();
    }

    public function isClosed(): bool
    {
        return $this->stream->isClosed();
    }

    public function onClose(\Closure $onClose): void
    {
        $this->stream->onClose($onClose);
    }

    public function isReadable(): bool
    {
        return $this->stream->isReadable();
    }

    public function getIterator(): \Traversable
    {
        while (null !== $chunk = $this->read()) {
            yield $chunk;
        }
    }
}

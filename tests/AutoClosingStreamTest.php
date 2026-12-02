<?php

declare(strict_types=1);

namespace Phptg\TransportAmphp\Tests;

use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\ReadableStream;
use Phptg\TransportAmphp\AutoClosingStream;
use PHPUnit\Framework\TestCase;

use function Amp\ByteStream\buffer;
use function Amp\File\openFile;

final class AutoClosingStreamTest extends TestCase
{
    public function testReadsTheUnderlyingStream(): void
    {
        $stream = new AutoClosingStream(new ReadableIterableStream(['a', 'b']));

        $this->assertSame('a', $stream->read());
        $this->assertSame('b', $stream->read());
        $this->assertNull($stream->read());
    }

    public function testClosesTheUnderlyingStreamWhenItEnds(): void
    {
        $underlyingStream = new ReadableIterableStream(['a', 'b']);
        $stream = new AutoClosingStream($underlyingStream);

        $stream->read();
        $stream->read();
        $this->assertFalse($underlyingStream->isClosed());
        $this->assertFalse($stream->isClosed());
        $this->assertTrue($stream->isReadable());

        $this->assertNull($stream->read());
        $this->assertTrue($underlyingStream->isClosed());
        $this->assertTrue($stream->isClosed());
        $this->assertFalse($stream->isReadable());
    }

    public function testClosesTheUnderlyingStreamOnClosing(): void
    {
        $underlyingStream = new ReadableIterableStream(['a']);
        $stream = new AutoClosingStream($underlyingStream);

        $stream->close();

        $this->assertTrue($underlyingStream->isClosed());
        $this->assertTrue($stream->isClosed());
        $this->assertFalse($stream->isReadable());
    }

    public function testPassesClosingCallbacksToTheUnderlyingStream(): void
    {
        $underlyingStream = $this->createMock(ReadableStream::class);
        $onClose = static function (): void {};
        $underlyingStream
            ->expects($this->once())
            ->method('onClose')
            ->with($onClose);

        (new AutoClosingStream($underlyingStream))->onClose($onClose);
    }

    public function testIsIterable(): void
    {
        $stream = new AutoClosingStream(new ReadableIterableStream(['a', 'b']));

        $this->assertSame(['a', 'b'], iterator_to_array($stream, false));
        $this->assertTrue($stream->isClosed());
    }

    public function testClosesAFileWhenItEnds(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'phptg-');
        $this->assertIsString($path);
        $this->assertSame(12, file_put_contents($path, 'file content'));

        try {
            $stream = new AutoClosingStream(openFile($path, 'r'));

            $this->assertSame('file content', buffer($stream));
            $this->assertTrue($stream->isClosed());
        } finally {
            unlink($path);
        }
    }
}

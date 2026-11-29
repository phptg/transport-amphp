<?php

declare(strict_types=1);

namespace Phptg\TransportAmphp\Tests\Support;

/**
 * Stream wrapper for the `php://` scheme that fails every write by returning fewer bytes than given, as `fwrite()`
 * does when the underlying storage is unavailable. The stream is always empty, because no data is ever stored.
 * It is registered in place of the built-in `php://` wrapper to test how the transport handles a failed write to
 * `php://temp`, which cannot be made unwritable otherwise.
 */
final class UnwritableTempStream
{
    /**
     * The stream context, set by PHP on the instance before {@see self::stream_open()} is called.
     *
     * @api Used by PHP itself, not by the code of this package.
     * @var resource|null
     */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    /**
     * @return int The number of bytes written, which is always zero.
     */
    public function stream_write(string $data): int
    {
        return 0;
    }

    public function stream_read(int $count): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return true;
    }

    public function stream_tell(): int
    {
        return 0;
    }

    public function stream_close(): void {}
}

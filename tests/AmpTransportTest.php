<?php

declare(strict_types=1);

namespace Phptg\TransportAmphp\Tests;

use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\StreamException;
use Amp\DeferredCancellation;
use Amp\File\File;
use Amp\File\FilesystemDriver;
use Amp\File\FilesystemException;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\HttpException;
use Composer\Autoload\ClassLoader;
use Phptg\BotApi\Transport\ApiResponse;
use Phptg\BotApi\Transport\DownloadFileException;
use Phptg\BotApi\Transport\MimeTypeResolver\MimeTypeResolverInterface;
use Phptg\BotApi\Type\InputFile;
use Phptg\TransportAmphp\AmpTransport;
use Phptg\TransportAmphp\Tests\Support\FakeInterceptor;
use Phptg\TransportAmphp\Tests\Support\UnwritableTempStream;
use LogicException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function Amp\ByteStream\buffer;
use function Amp\File\createDefaultDriver;
use function Amp\File\filesystem;
use function Amp\Socket\listen;
use function Amp\async;
use function ltrim;
use function str_replace;
use function strlen;

final class AmpTransportTest extends TestCase
{
    private const FAKE_URL = 'http://example.com/bot123456:ABC-DEF1234/test';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
        }
    }

    public function testWorksWithDefaultClient(): void
    {
        $server = listen('127.0.0.1:0');
        $address = (string) $server->getAddress();
        $rawRequest = '';

        $serverFuture = async(function () use ($server, &$rawRequest): void {
            while (($socket = $server->accept()) !== null) {
                while (!str_contains($rawRequest, "\r\n\r\n")) {
                    $chunk = $socket->read();
                    if ($chunk === null) {
                        break;
                    }

                    $rawRequest .= $chunk;
                }

                $socket->write("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 11\r\nConnection: close\r\n\r\n{\"ok\":true}");
                $socket->end();
            }
        });

        try {
            $response = (new AmpTransport())->get("http://$address/bot123456:ABC-DEF1234/getMe");
        } finally {
            $server->close();
        }

        $serverFuture->await();

        $this->assertEquals(new ApiResponse(200, '{"ok":true}'), $response);
        $this->assertStringStartsWith("GET /bot123456:ABC-DEF1234/getMe HTTP/1.1\r\n", $rawRequest);
    }

    public function testGet(): void
    {
        $interceptor = FakeInterceptor::ok();
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $response = $transport->get(self::FAKE_URL);

        $this->assertEquals(new ApiResponse(200, '{"ok":true}'), $response);

        $request = $interceptor->sentRequest();
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame(self::FAKE_URL, (string) $request->getUri());
        $this->assertSame([], $request->getHeaders());
        $this->assertSame('', buffer($request->getBody()->getContent()));
        $this->assertSame(10.0, $request->getTcpConnectTimeout());
        $this->assertSame(10.0, $request->getTlsHandshakeTimeout());
        $this->assertSame(60.0, $request->getTransferTimeout());
        $this->assertSame(60.0, $request->getInactivityTimeout());
    }

    public function testLongPoll(): void
    {
        $interceptor = FakeInterceptor::ok();
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $response = $transport->longPoll(self::FAKE_URL, 30);

        $this->assertEquals(new ApiResponse(200, '{"ok":true}'), $response);

        $request = $interceptor->sentRequest();
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame(self::FAKE_URL, (string) $request->getUri());
        $this->assertSame(40.0, $request->getTransferTimeout());
        $this->assertSame(40.0, $request->getInactivityTimeout());
    }

    public function testPost(): void
    {
        $interceptor = FakeInterceptor::ok();
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $response = $transport->post(self::FAKE_URL, '{"chat_id":1}', ['Content-Type' => 'application/json']);

        $this->assertEquals(new ApiResponse(200, '{"ok":true}'), $response);

        $request = $interceptor->sentRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame(self::FAKE_URL, (string) $request->getUri());
        $this->assertSame('{"chat_id":1}', buffer($request->getBody()->getContent()));
        $this->assertSame('application/json', $request->getHeader('Content-Type'));
        $this->assertSame(60.0, $request->getTransferTimeout());
        $this->assertSame(60.0, $request->getInactivityTimeout());
    }

    /**
     * @param array<non-empty-string, string> $headers
     */
    #[TestWith([[]])]
    #[TestWith([['Content-Type' => 'application/json']])]
    public function testPostWithoutBody(array $headers): void
    {
        $interceptor = FakeInterceptor::ok();
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $transport->post(self::FAKE_URL, '', $headers);

        $request = $interceptor->sentRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('', buffer($request->getBody()->getContent()));
        $this->assertSame(
            array_map(static fn(string $value): array => [$value], array_change_key_case($headers, CASE_LOWER)),
            $request->getHeaders(),
        );
    }

    public function testConfiguredTimeoutsAreAppliedToRequests(): void
    {
        $interceptor = FakeInterceptor::ok();
        $transport = new AmpTransport(
            (new HttpClientBuilder())->intercept($interceptor)->build(),
            tcpConnectTimeout: 1.5,
            tlsHandshakeTimeout: 2.5,
            apiTransferTimeout: 3.5,
            uploadTransferTimeout: 4.5,
            longPollingTimeoutMargin: 5.5,
            downloadTransferTimeout: 6.5,
            downloadInactivityTimeout: 7.5,
            downloadBodySizeLimit: 100,
        );

        $transport->get(self::FAKE_URL);
        $request = $interceptor->sentRequest();
        $this->assertSame(1.5, $request->getTcpConnectTimeout());
        $this->assertSame(2.5, $request->getTlsHandshakeTimeout());
        $this->assertSame(3.5, $request->getTransferTimeout());
        $this->assertSame(3.5, $request->getInactivityTimeout());

        $transport->longPoll(self::FAKE_URL, 30);
        $request = $interceptor->sentRequest();
        $this->assertSame(35.5, $request->getTransferTimeout());
        $this->assertSame(35.5, $request->getInactivityTimeout());

        $transport->post(self::FAKE_URL, '', []);
        $request = $interceptor->sentRequest();
        $this->assertSame(3.5, $request->getTransferTimeout());
        $this->assertSame(3.5, $request->getInactivityTimeout());

        $transport->postWithFiles(self::FAKE_URL, [], []);
        $request = $interceptor->sentRequest();
        $this->assertSame(4.5, $request->getTransferTimeout());
        $this->assertSame(4.5, $request->getInactivityTimeout());

        $transport->downloadFileStream(self::FAKE_URL);
        $request = $interceptor->sentRequest();
        $this->assertSame(1.5, $request->getTcpConnectTimeout());
        $this->assertSame(2.5, $request->getTlsHandshakeTimeout());
        $this->assertSame(6.5, $request->getTransferTimeout());
        $this->assertSame(7.5, $request->getInactivityTimeout());
        $this->assertSame(100, $request->getBodySizeLimit());
    }

    public function testPostWithFiles(): void
    {
        $photoPath = $this->createFile('photo.jpg', 'jpeg data');
        $thumb = fopen('php://temp', 'rb+');
        $this->assertIsResource($thumb);
        $this->assertSame(10, fwrite($thumb, 'thumb data'));
        $interceptor = FakeInterceptor::ok();
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $response = $transport->postWithFiles(
            self::FAKE_URL,
            ['chat_id' => '123', 'caption' => ''],
            ['photo' => new InputFile($photoPath), 'thumb' => new InputFile($thumb, 'thumb.png')],
        );

        $this->assertEquals(new ApiResponse(200, '{"ok":true}'), $response);

        $request = $interceptor->sentRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame(self::FAKE_URL, (string) $request->getUri());
        $this->assertSame(600.0, $request->getTransferTimeout());
        $this->assertSame(600.0, $request->getInactivityTimeout());

        // One of the files is a stream, so the body length is not known in advance.
        $this->assertNull($request->getBody()->getContentLength());

        $this->assertMultipartBody($interceptor, [
            "Content-Disposition: form-data; name=\"chat_id\"\r\n\r\n123",
            "Content-Disposition: form-data; name=\"caption\"\r\n\r\n",
            "Content-Disposition: form-data; name=\"photo\"; filename=\"photo.jpg\"\r\nContent-Type: image/jpeg\r\nContent-Transfer-Encoding: binary\r\n\r\njpeg data",
            "Content-Disposition: form-data; name=\"thumb\"; filename=\"thumb.png\"\r\nContent-Type: image/png\r\nContent-Transfer-Encoding: binary\r\n\r\nthumb data",
        ]);
    }

    public function testPostWithFilesWithoutFiles(): void
    {
        $interceptor = FakeInterceptor::ok();
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $transport->postWithFiles(self::FAKE_URL, ['chat_id' => '123', 'caption' => ''], []);

        // Without files the form is sent URL-encoded.
        $request = $interceptor->sentRequest();
        $this->assertSame('POST', $request->getMethod());
        $body = $request->getBody();
        $this->assertSame('application/x-www-form-urlencoded', $body->getContentType());
        $this->assertSame('chat_id=123&caption=', buffer($body->getContent()));
    }

    /**
     * The `amphp/file` package is optional, so uploading a file by its path has to fail with a clear message when
     * the package is missing.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPostWithFileByPathFailsWithoutAmpFile(): void
    {
        // Simulates the missing package: the Composer autoloader must not be able to load the `Amp\File\*` classes.
        // The test runs in a separate process, where none of them is loaded yet.
        foreach (spl_autoload_functions() as $autoloader) {
            if (is_array($autoloader) && $autoloader[0] instanceof ClassLoader) {
                $autoloader[0]->setPsr4('Amp\\File\\', []);
            }
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The amphp/file package is required');

        (new AmpTransport())->postWithFiles(self::FAKE_URL, [], ['photo' => new InputFile('/non-existent/photo.jpg')]);
    }

    public function testPostWithFileByPathGivenAsFileUri(): void
    {
        $photoPath = $this->createFile('photo.jpg', 'jpeg data');
        $uri = 'FILE://LOCALHOST/' . ltrim($photoPath, '/');

        // The default driver opens files with PHP `fopen()`, which understands `file://` URIs, unlike the UV one,
        // so the path passed to the driver is checked explicitly. The driver is application-wide, so it is
        // replaced back with the default one in `finally`.
        $defaultDriver = createDefaultDriver();
        $driver = $this->createMock(FilesystemDriver::class);
        $driver
            ->expects($this->once())
            ->method('openFile')
            ->with(self::identicalTo($photoPath))
            ->willReturnCallback(static fn(string $path, string $mode): File => $defaultDriver->openFile($path, $mode));
        $driver
            ->expects($this->once())
            ->method('getStatus')
            ->with(self::identicalTo($photoPath))
            ->willReturnCallback(static fn(string $path): ?array => $defaultDriver->getStatus($path));
        filesystem($driver);
        try {
            $interceptor = FakeInterceptor::ok();
            $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

            $transport->postWithFiles(self::FAKE_URL, [], ['photo' => new InputFile($uri)]);

            $request = $interceptor->sentRequest();
            // The file is streamed by its path, so the body length is known in advance.
            $this->assertIsInt($request->getBody()->getContentLength());
            $this->assertMultipartBody($interceptor, [
                "Content-Disposition: form-data; name=\"photo\"; filename=\"photo.jpg\"\r\nContent-Type: image/jpeg\r\nContent-Transfer-Encoding: binary\r\n\r\njpeg data",
            ]);
        } finally {
            filesystem(createDefaultDriver());
        }
    }

    public function testPostWithFileByPathGivenAsFileUriWithDriveLetter(): void
    {
        $driver = $this->createMock(FilesystemDriver::class);
        $driver
            ->expects($this->once())
            ->method('openFile')
            ->with(self::identicalTo('C:/dir/photo.jpg'))
            ->willThrowException(new FilesystemException('Failed to open file'));
        filesystem($driver);
        $interceptor = FakeInterceptor::ok();
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        try {
            $this->expectException(HttpException::class);
            $this->expectExceptionMessage('Failed to open file: file:///C:/dir/photo.jpg');
            $transport->postWithFiles(self::FAKE_URL, [], ['photo' => new InputFile('file:///C:/dir/photo.jpg')]);
        } finally {
            filesystem(createDefaultDriver());
        }
    }

    /**
     * The metadata of a file opened via a `file://` URI keeps the URI as its path, so the transport converts it
     * to a plain path as well.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testPostWithFileByRegularFileResource(bool $openByFileUri): void
    {
        $photoPath = $this->createFile('photo.jpg', 'jpeg data');
        $resource = fopen($openByFileUri ? self::toFileUri($photoPath) : $photoPath, 'rb');
        $this->assertIsResource($resource);
        try {
            // Move the pointer: the file is read by the transport by its path, so the pointer must not matter.
            $this->assertSame('jpeg ', fread($resource, 5));

            // The default driver opens files with PHP `fopen()`, which understands `file://` URIs, unlike the UV
            // one, so the path passed to the driver is checked explicitly. The driver is application-wide, so it
            // is replaced back with the default one in `finally`.
            $defaultDriver = createDefaultDriver();
            $driver = $this->createMock(FilesystemDriver::class);
            $driver
                ->expects($this->once())
                ->method('openFile')
                ->with(self::identicalTo($photoPath))
                ->willReturnCallback(static fn(string $path, string $mode): File => $defaultDriver->openFile($path, $mode));
            $driver
                ->expects($this->once())
                ->method('getStatus')
                ->with(self::identicalTo($photoPath))
                ->willReturnCallback(static fn(string $path): ?array => $defaultDriver->getStatus($path));
            filesystem($driver);

            $interceptor = FakeInterceptor::ok();
            $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

            $transport->postWithFiles(self::FAKE_URL, [], ['photo' => new InputFile($resource)]);

            $request = $interceptor->sentRequest();
            $this->assertIsInt($request->getBody()->getContentLength());
            $this->assertSame(5, ftell($resource));
            $this->assertMultipartBody($interceptor, [
                "Content-Disposition: form-data; name=\"photo\"; filename=\"photo.jpg\"\r\nContent-Type: image/jpeg\r\nContent-Transfer-Encoding: binary\r\n\r\njpeg data",
            ]);
        } finally {
            filesystem(createDefaultDriver());
            fclose($resource);
        }
    }

    public function testPostWithFileBySeekableStreamResource(): void
    {
        $resource = fopen('php://temp', 'rb+');
        $this->assertIsResource($resource);
        $this->assertSame(9, fwrite($resource, 'temp data'));
        // The pointer is now at the end of the data, so the resource has to be rewound by the transport.
        $interceptor = FakeInterceptor::ok();
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $transport->postWithFiles(self::FAKE_URL, [], ['document' => new InputFile($resource)]);

        $request = $interceptor->sentRequest();
        // A stream is uploaded without a known length.
        $this->assertNull($request->getBody()->getContentLength());
        // There is no way to determine the filename of such a resource, so it is sent empty.
        $this->assertMultipartBody($interceptor, [
            "Content-Disposition: form-data; name=\"document\"; filename=\"\"\r\nContent-Transfer-Encoding: binary\r\n\r\ntemp data",
        ]);
    }

    public function testPostWithFileBySeekableStreamResourceWithFilename(): void
    {
        $resource = fopen('php://temp', 'r+');
        $this->assertIsResource($resource);
        $this->assertSame(9, fwrite($resource, 'text data'));
        $interceptor = FakeInterceptor::ok();
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $transport->postWithFiles(self::FAKE_URL, [], ['document' => new InputFile($resource, 'notes.txt')]);

        $this->assertMultipartBody($interceptor, [
            "Content-Disposition: form-data; name=\"document\"; filename=\"notes.txt\"\r\nContent-Type: text/plain\r\nContent-Transfer-Encoding: binary\r\n\r\ntext data",
        ]);
    }

    public function testPostWithFileByNonSeekableStreamResource(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('stream_socket_pair() is not implemented on Windows.');
        }

        // A socket is a readable resource which is not seekable and whose metadata has neither `uri` nor `wrapper_type`.
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($pair);
        [$readEnd, $writeEnd] = $pair;
        $this->assertSame(11, fwrite($writeEnd, 'socket data'));
        fclose($writeEnd);
        $interceptor = FakeInterceptor::ok();
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $transport->postWithFiles(self::FAKE_URL, [], ['photo' => new InputFile($readEnd)]);

        $request = $interceptor->sentRequest();
        $this->assertNull($request->getBody()->getContentLength());
        $this->assertMultipartBody($interceptor, [
            "Content-Disposition: form-data; name=\"photo\"; filename=\"\"\r\nContent-Transfer-Encoding: binary\r\n\r\nsocket data",
        ]);
    }

    public function testPostWithFilesUsesMimeTypeResolver(): void
    {
        $photoPath = $this->createFile('photo.unknown-extension', 'data');
        $photo = new InputFile($photoPath);
        $resolver = $this->createMock(MimeTypeResolverInterface::class);
        $resolver
            ->expects($this->once())
            ->method('resolve')
            ->with($this->identicalTo($photo))
            ->willReturn('application/x-photo');
        $interceptor = FakeInterceptor::ok();
        $transport = new AmpTransport(
            (new HttpClientBuilder())->intercept($interceptor)->build(),
            mimeTypeResolver: $resolver,
        );

        $transport->postWithFiles(self::FAKE_URL, [], ['photo' => $photo]);

        $this->assertMultipartBody($interceptor, [
            "Content-Disposition: form-data; name=\"photo\"; filename=\"photo.unknown-extension\"\r\nContent-Type: application/x-photo\r\nContent-Transfer-Encoding: binary\r\n\r\ndata",
        ]);
    }

    public function testDownloadFile(): void
    {
        $interceptor = FakeInterceptor::respondingWith(200, 'file content');
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $stream = $transport->downloadFile(self::FAKE_URL);

        $this->assertIsResource($stream);
        $this->assertSame('stream', get_resource_type($stream));
        $this->assertSame('php://temp', stream_get_meta_data($stream)['uri'] ?? null);
        // The stream is rewound, so it is ready for reading.
        $this->assertSame(0, ftell($stream));
        $this->assertSame('file content', stream_get_contents($stream));
        fclose($stream);

        $request = $interceptor->sentRequest();
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame(self::FAKE_URL, (string) $request->getUri());
        $this->assertSame(10.0, $request->getTcpConnectTimeout());
        $this->assertSame(10.0, $request->getTlsHandshakeTimeout());
        $this->assertSame(300.0, $request->getTransferTimeout());
        $this->assertSame(10.0, $request->getInactivityTimeout());
        $this->assertSame(22020096, $request->getBodySizeLimit());
    }

    public function testDownloadFileWithBodyInSeveralChunks(): void
    {
        $interceptor = FakeInterceptor::respondingWith(200, new ReadableIterableStream(['foo', 'bar', 'baz']));
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $stream = $transport->downloadFile(self::FAKE_URL);

        $this->assertIsResource($stream);
        $this->assertSame('foobarbaz', stream_get_contents($stream));
        fclose($stream);
    }

    public function testDownloadFileWithEmptyBody(): void
    {
        $interceptor = FakeInterceptor::respondingWith(200, new ReadableIterableStream([]));
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $stream = $transport->downloadFile(self::FAKE_URL);

        $this->assertIsResource($stream);
        $this->assertSame(0, ftell($stream));
        $this->assertSame('', stream_get_contents($stream));
        fclose($stream);
    }

    #[TestWith([404])]
    #[TestWith([204])]
    public function testDownloadFileFailsOnNon200Response(int $status): void
    {
        $interceptor = FakeInterceptor::respondingWith($status);
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $exception = null;
        try {
            $transport->downloadFile(self::FAKE_URL);
        } catch (DownloadFileException $exception) {
        }

        $this->assertInstanceOf(DownloadFileException::class, $exception);
        $this->assertSame("Failed to download file. HTTP status code: $status.", $exception->getMessage());
        $this->assertInstanceOf(HttpException::class, $exception->getPrevious());
        $this->assertSame("Failed to download file. HTTP status code: $status.", $exception->getPrevious()->getMessage());
    }

    public function testDownloadFileFailsWhenBodyReadingFails(): void
    {
        $error = new StreamException('Socket disconnected prior to response completion');
        $body = new ReadableIterableStream(
            (static function () use ($error): \Generator {
                yield 'partial';
                throw $error;
            })(),
        );
        $interceptor = FakeInterceptor::respondingWith(200, $body);
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $exception = null;
        try {
            $transport->downloadFile(self::FAKE_URL);
        } catch (DownloadFileException $exception) {
        }

        $this->assertInstanceOf(DownloadFileException::class, $exception);
        $this->assertSame('Socket disconnected prior to response completion', $exception->getMessage());
        $this->assertSame($error, $exception->getPrevious());
    }

    public function testDownloadFileFailsWhenTemporaryStreamIsNotWritable(): void
    {
        $interceptor = FakeInterceptor::respondingWith(200, 'file content');
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        // `php://temp` always writes successfully, so the built-in `php://` wrapper is replaced with a failing one
        // for the duration of the download.
        stream_wrapper_unregister('php');
        $this->assertTrue(stream_wrapper_register('php', UnwritableTempStream::class));

        try {
            $this->expectException(DownloadFileException::class);
            $this->expectExceptionMessage('Failed to write the downloaded file to the temporary stream.');
            $transport->downloadFile(self::FAKE_URL);
        } finally {
            stream_wrapper_restore('php');
        }
    }

    public function testDownloadFileStream(): void
    {
        $interceptor = FakeInterceptor::respondingWith(200, new ReadableIterableStream(['foo', 'bar']));
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $payload = $transport->downloadFileStream(self::FAKE_URL);

        $this->assertSame($interceptor->response?->getBody(), $payload);
        $this->assertSame('foobar', buffer($payload));

        $request = $interceptor->sentRequest();
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame(self::FAKE_URL, (string) $request->getUri());
        $this->assertSame(10.0, $request->getTcpConnectTimeout());
        $this->assertSame(10.0, $request->getTlsHandshakeTimeout());
        $this->assertSame(300.0, $request->getTransferTimeout());
        $this->assertSame(10.0, $request->getInactivityTimeout());
        $this->assertSame(22020096, $request->getBodySizeLimit());
    }

    public function testDownloadFileStreamFailsOnNon200Response(): void
    {
        $body = new ReadableIterableStream(['error body']);
        $interceptor = FakeInterceptor::respondingWith(404, $body);
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());

        $exception = null;
        try {
            $transport->downloadFileStream(self::FAKE_URL);
        } catch (HttpException $exception) {
        }

        $this->assertInstanceOf(HttpException::class, $exception);
        $this->assertSame('Failed to download file. HTTP status code: 404.', $exception->getMessage());
        $this->assertTrue($body->isClosed());
    }

    public function testDownloadFileStreamPassesCancellation(): void
    {
        $interceptor = FakeInterceptor::respondingWith(200, 'file content');
        $transport = new AmpTransport((new HttpClientBuilder())->intercept($interceptor)->build());
        $cancellation = new DeferredCancellation();

        $transport->downloadFileStream(self::FAKE_URL, $cancellation->getCancellation());

        $this->assertSame($cancellation->getCancellation(), $interceptor->cancellation);
    }

    /**
     * Creates a file with the given name and content in the temporary directory and returns its path.
     * The file is deleted in {@see self::tearDown()}.
     */
    private function createFile(string $filename, string $content): string
    {
        $directory = str_replace('\\', '/', sys_get_temp_dir()) . '/' . uniqid('phptg-');
        $this->assertTrue(mkdir($directory));

        $path = $directory . '/' . $filename;
        $this->assertSame(strlen($content), file_put_contents($path, $content));

        // The file is registered before its directory, so that it is deleted first in tearDown().
        $this->files[] = $path;
        $this->files[] = $directory;

        return $path;
    }

    private static function toFileUri(string $path): string
    {
        return 'file://' . (DIRECTORY_SEPARATOR === '/' ? '' : '/') . $path;
    }

    /**
     * @param list<string> $parts The expected parts of the multipart body, each one being the headers and the content
     * of the part, without the surrounding boundary.
     */
    private function assertMultipartBody(FakeInterceptor $interceptor, array $parts): void
    {
        $body = $interceptor->sentRequest()->getBody();
        $contentType = $body->getContentType();
        $this->assertNotNull($contentType);
        $this->assertMatchesRegularExpression('~^multipart/form-data; boundary=[0-9a-f]{32}$~', $contentType);
        $boundary = substr($contentType, strlen('multipart/form-data; boundary='));

        $this->assertSame(
            "--$boundary\r\n" . implode("\r\n--$boundary\r\n", $parts) . "\r\n--$boundary--\r\n",
            buffer($body->getContent()),
        );
    }
}

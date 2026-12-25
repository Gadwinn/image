<?php

declare(strict_types=1);

namespace G\Image\Tests\Driver;

use Closure;
use G\Image\Driver\GDDriver;
use G\Image\Driver\UrlFetcher;
use G\Image\Exception\ImageLoadException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class UrlFetcherTest extends TestCase
{
    /** @var list<resource> */
    private static array $servers = [];

    private static int $port = 0;

    private static int $rawPort = 0;

    public static function setUpBeforeClass(): void
    {
        $fixtures      = dirname(__DIR__) . '/Fixture';
        self::$port    = self::serve(static fn (int $port): array => ['-S', "127.0.0.1:$port", "$fixtures/server.php"]);
        self::$rawPort = self::serve(static fn (int $port): array => ["$fixtures/raw-server.php", (string) $port]);
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }

        self::$servers = [];
    }

    /**
     * Start a PHP server on a free port.
     *
     * @param Closure(int): list<string> $arguments
     */
    private static function serve(Closure $arguments): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $null   = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $server = proc_open(
            [PHP_BINARY, ...$arguments($port)],
            [['pipe', 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes,
        );
        self::assertNotFalse($server);
        self::$servers[] = $server;

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $connection = @fsockopen('127.0.0.1', $port, $code, $message, 0.1);
            if ($connection !== false) {
                fclose($connection);

                return $port;
            }

            usleep(50_000);
        }

        self::fail('The test server did not start.');
    }

    // ── Refused before any connection ─────────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function refusedUrls(): iterable
    {
        yield 'file' => ['file:///etc/passwd'];
        yield 'phar' => ['phar://x.phar/a.png'];
        yield 'no scheme' => ['example.com/a.png'];
        yield 'no host' => ['http:///a.png'];
        yield 'line break' => ["http://example.com/a\r\nX-Injected: 1"];
        yield 'space' => ['http://example.com/a b'];
        yield 'loopback' => ['http://127.0.0.1/a.png'];
        yield 'loopback, decimal' => ['http://2130706433/a.png'];
        yield 'loopback, IPv6' => ['http://[::1]/a.png'];
        yield 'loopback, IPv4 in IPv6' => ['http://[::ffff:127.0.0.1]/a.png'];
        yield 'loopback, by name' => ['http://localhost/a.png'];
        yield 'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'private network' => ['https://192.168.1.1/a.png'];
        yield 'shared address space' => ['http://100.64.0.1/a.png'];
        yield 'unspecified' => ['http://0.0.0.0/a.png'];
    }

    #[DataProvider('refusedUrls')]
    public function testUrlIsRefused(string $url): void
    {
        $this->expectException(ImageLoadException::class);
        (new UrlFetcher())->fetch($url);
    }

    public function testDriverRefusesPrivateAddresses(): void
    {
        $this->expectException(ImageLoadException::class);
        $this->expectExceptionMessage('not on the public Internet');
        (new GDDriver())->fromUrl('http://127.0.0.1:' . self::$port . '/request');
    }

    // ── Download ──────────────────────────────────────────────────────────

    public function testRequest(): void
    {
        $answer = $this->fetcher()->fetch('HTTP://us%65r:p%40ss@localhost:' . self::$port . '/request?a=1&b=%20');

        self::assertSame(
            [
                'uri'           => '/request?a=1&b=%20',
                'host'          => 'localhost:' . self::$port,
                'authorization' => 'Basic ' . base64_encode('user:p@ss'),
            ],
            json_decode($answer, true),
        );
    }

    public function testRedirectIsNotFollowed(): void
    {
        $this->expectException(ImageLoadException::class);
        $this->expectExceptionMessage('redirects are not followed');
        $this->fetcher()->fetch($this->url('/redirect'));
    }

    public function testErrorHidesCredentialsAndQuery(): void
    {
        try {
            $this->fetcher()->fetch('http://user:s3cret@127.0.0.1:' . self::$port . '/missing.png?token=abc');
            self::fail('The image does not exist.');
        } catch (ImageLoadException $e) {
            self::assertStringContainsString('http://127.0.0.1/missing.png', $e->getMessage());
            self::assertStringNotContainsString('s3cret', $e->getMessage() . $e->getPrevious()?->getMessage());
            self::assertStringNotContainsString('token', $e->getMessage() . $e->getPrevious()?->getMessage());
        }
    }

    public function testLengthIsLimited(): void
    {
        self::assertSame(200_000, strlen($this->fetcher(maxLength: 200_000)->fetch($this->url('/large'))));

        $this->expectException(ImageLoadException::class);
        $this->expectExceptionMessage('larger than 199999 bytes');
        $this->fetcher(maxLength: 199_999)->fetch($this->url('/large'));
    }

    public function testDurationIsLimited(): void
    {
        $start = microtime(true);

        try {
            $this->fetcher(maxDuration: 1)->fetch($this->url('/slow'));
            self::fail('The download takes 3 seconds.');
        } catch (ImageLoadException) {
            self::assertLessThan(2.5, microtime(true) - $start);
        }
    }

    public function testDurationCoversTheHeaders(): void
    {
        $start = microtime(true);

        try {
            $this->fetcher(maxDuration: 1)->fetch($this->rawUrl('/endless-headers'));
            self::fail('The headers take 3 seconds.');
        } catch (ImageLoadException) {
            self::assertLessThan(2.5, microtime(true) - $start);
        }
    }

    public function testLengthCoversTheHeaders(): void
    {
        $this->expectException(ImageLoadException::class);
        $this->expectExceptionMessage('larger than 1000 bytes');
        $this->fetcher(maxLength: 1000)->fetch($this->rawUrl('/large-headers'));
    }

    public function testChunksAreJoined(): void
    {
        self::assertSame("hello, \r\n0\r\n\r\nyou", $this->fetcher()->fetch($this->rawUrl('/chunks')));
    }

    #[TestWith(['/cut'])]
    #[TestWith(['/cut-chunks'])]
    public function testIncompleteDownloadIsRefused(string $path): void
    {
        $this->expectException(ImageLoadException::class);
        $this->expectExceptionMessage('was cut');
        $this->fetcher()->fetch($this->rawUrl($path));
    }

    public function testPathIsSentAsGiven(): void
    {
        self::assertSame('//request', $this->uri($this->url('//request')));
        self::assertSame('/', $this->uri('http://127.0.0.1:' . self::$port));
        self::assertSame('/?a=1', $this->uri('http://127.0.0.1:' . self::$port . '?a=1#top'));
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function fetcher(int $maxLength = 1_000_000, int $maxDuration = 10): UrlFetcher
    {
        return new UrlFetcher(true, $maxLength, $maxDuration);
    }

    private function url(string $path): string
    {
        return 'http://127.0.0.1:' . self::$port . $path;
    }

    private function rawUrl(string $path): string
    {
        return 'http://127.0.0.1:' . self::$rawPort . $path;
    }

    private function uri(string $url): mixed
    {
        $answer = json_decode($this->fetcher()->fetch($url), true);

        return is_array($answer) ? $answer['uri'] : null;
    }
}

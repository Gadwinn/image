<?php

declare(strict_types=1);

namespace G\Image\Driver;

use G\Image\Exception\ImageLoadException;

/**
 * Downloads the image behind an http(s) URL, assuming the URL is not trusted.
 *
 * - only http and https: any other stream wrapper would read local files;
 * - public addresses only, resolved once and connected to as resolved, so
 *   that a DNS answer cannot change between the check and the connection;
 * - redirects are not followed: they would lead anywhere;
 * - size and duration of the download are bounded, headers included;
 * - the credentials and the query string never reach the error messages.
 *
 * @internal
 */
final class UrlFetcher
{
    /** Longest silence of the server, in seconds. */
    private const TIMEOUT = 10;

    /** Longest download, in seconds. */
    private const MAX_DURATION = 30;

    /** Largest download, in bytes (64 MiB). */
    private const MAX_LENGTH = 67_108_864;

    /** Room left for the headers, in bytes. */
    private const MAX_HEADERS_LENGTH = 65_536;

    private const CHUNK_LENGTH = 65_536;

    private const ROOT = '/';

    private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];
    private const TRANSPORTS    = ['http' => 'tcp', 'https' => 'ssl'];

    public function __construct(
        private readonly bool $allowPrivateAddresses = false,
        private readonly int $maxLength = self::MAX_LENGTH,
        private readonly int $maxDuration = self::MAX_DURATION,
    ) {
    }

    /**
     * @throws ImageLoadException When the URL is refused or cannot be downloaded.
     */
    public function fetch(string $url): string
    {
        $parts  = preg_match('/[\x00-\x20\x7F]/', $url) === 0 ? parse_url($url) : false;
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';

        if (!is_array($parts) || !isset(self::DEFAULT_PORTS[$scheme], $parts['host'])) {
            throw new ImageLoadException('Only http and https URLs can be fetched, and this one is not valid.');
        }

        $host   = trim($parts['host'], '[]');
        $port   = $parts['port'] ?? self::DEFAULT_PORTS[$scheme];
        $path   = $parts['path'] ?? self::ROOT;
        $label  = sprintf('%s://%s%s', $scheme, $parts['host'], $path);
        $query  = isset($parts['query']) ? '?' . $parts['query'] : '';

        $request = [
            'GET ' . $path . $query . ' HTTP/1.1',
            'Host: ' . $parts['host'] . (isset($parts['port']) ? ':' . $port : ''),
            'Connection: close',
        ];

        $userAgent = (string) ini_get('user_agent');
        if ($userAgent !== '') {
            $request[] = 'User-Agent: ' . $userAgent;
        }

        if (isset($parts['user'])) {
            $credentials = rawurldecode($parts['user']) . ':' . rawurldecode($parts['pass'] ?? '');
            $request[]   = 'Authorization: Basic ' . base64_encode($credentials);
        }

        $address = sprintf('%s://%s:%d', self::TRANSPORTS[$scheme], $this->resolve($host), $port);
        $answer  = $this->exchange($address, $host, implode("\r\n", $request) . "\r\n\r\n", $label);

        return $this->body($answer, $label);
    }

    /**
     * Send the request and read the whole answer.
     *
     * Done over a socket: the "http" stream wrapper has no limit on the
     * duration and the size of the headers.
     *
     * @throws ImageLoadException When the download is refused, too long, too large or interrupted.
     */
    private function exchange(string $address, string $host, string $request, string $label): string
    {
        $context  = stream_context_create(['ssl' => ['peer_name' => $host]]);
        $deadline = microtime(true) + $this->maxDuration;
        $timeout  = min(self::TIMEOUT, $this->maxDuration);

        // Muted: the failures are reported by the exceptions below.
        set_error_handler(static fn (): bool => true);

        try {
            $stream = stream_socket_client($address, $code, $message, $timeout, STREAM_CLIENT_CONNECT, $context);

            if ($stream === false || fwrite($stream, $request) !== strlen($request)) {
                throw new ImageLoadException(sprintf('Failed to connect to the server of "%s".', $label));
            }

            return $this->download($stream, $label, $deadline);
        } finally {
            restore_error_handler();

            if (isset($stream) && is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Address to connect to, ready to be put in a URL.
     *
     * @throws ImageLoadException When the host is unknown or not public.
     */
    private function resolve(string $host): string
    {
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : gethostbynamel($host);

        if ($addresses === false || $addresses === []) {
            $records   = @dns_get_record($host, DNS_AAAA);
            $addresses = array_column(is_array($records) ? $records : [], 'ipv6');
        }

        $flags  = $this->allowPrivateAddresses ? 0 : FILTER_FLAG_GLOBAL_RANGE;
        $public = [];
        foreach ($addresses as $address) {
            $valid = filter_var($address, FILTER_VALIDATE_IP, $flags);
            if (is_string($valid)) {
                $public[] = $valid;
            }
        }
        // A host with a single private address is refused altogether
        if ($public === [] || count($public) !== count($addresses)) {
            throw new ImageLoadException(
                sprintf('The host "%s" is unknown or not on the public Internet.', $host)
            );
        }

        return str_contains($public[0], ':') ? '[' . $public[0] . ']' : $public[0];
    }

    /**
     * @param resource $stream
     *
     * @throws ImageLoadException When the download is too long, too large or interrupted.
     */
    private function download($stream, string $label, float $deadline): string
    {
        $data = '';

        while (!feof($stream)) {
            stream_set_timeout($stream, max(1, min(self::TIMEOUT, (int) ceil($deadline - microtime(true)))));
            $chunk = fread($stream, self::CHUNK_LENGTH);
            if ($chunk === false || stream_get_meta_data($stream)['timed_out'] || microtime(true) > $deadline) {
                throw $this->interrupted($label);
            }

            $data .= $chunk;
            $this->assertLength(strlen($data) - self::MAX_HEADERS_LENGTH, $label);
        }

        return $data;
    }

    /**
     * Body of a successful answer.
     *
     * @throws ImageLoadException When the answer is an error, a redirect, too large or incomplete.
     */
    private function body(string $answer, string $label): string
    {
        // Interim answers (1xx) may come first
        do {
            [$headers, $answer] = explode("\r\n\r\n", $answer, 2) + [1 => ''];
        } while (preg_match('#\AHTTP/\S+ 1\d\d\b#', $headers) === 1);

        if (preg_match('#\AHTTP/\S+ 2\d\d\b#', $headers) !== 1) {
            throw new ImageLoadException(
                sprintf('Failed to fetch the image from "%s" (redirects are not followed).', $label)
            );
        }

        if (preg_match('/^Transfer-Encoding:[ \t]*chunked[ \t]*\r?$/im', $headers) === 1) {
            $answer = $this->joinChunks($answer, $label);
        } elseif (preg_match('/^Content-Length:[ \t]*(\d+)[ \t]*\r?$/im', $headers, $match) === 1) {
            if (strlen($answer) < (int) $match[1]) {
                throw $this->interrupted($label);
            }

            $answer = substr($answer, 0, (int) $match[1]);
        }

        $this->assertLength(strlen($answer), $label);

        return $answer;
    }

    /**
     * Decode a body sent in chunks (RFC 9112 §7.1).
     *
     * @throws ImageLoadException When the last chunk is missing.
     */
    private function joinChunks(string $data, string $label): string
    {
        $body     = '';
        $position = 0;

        while (preg_match('/\G([0-9a-f]{1,8})[ \t]*(?:;[^\r\n]*)?\r\n/i', $data, $match, 0, $position) === 1) {
            $length = (int) hexdec($match[1]);
            if ($length === 0) {
                return $body;
            }

            $body     .= substr($data, $position + strlen($match[0]), $length);
            $position += strlen($match[0]) + $length + strlen("\r\n");
        }

        throw $this->interrupted($label);
    }

    private function interrupted(string $label): ImageLoadException
    {
        return new ImageLoadException(sprintf('The download of "%s" took too long or was cut.', $label));
    }

    private function assertLength(int $length, string $label): void
    {
        if ($length > $this->maxLength) {
            throw new ImageLoadException(
                sprintf('The image at "%s" is larger than %d bytes.', $label, $this->maxLength)
            );
        }
    }
}

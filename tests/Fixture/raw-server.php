<?php

declare(strict_types=1);

// Server started by UrlFetcherTest for the answers that "php -S" cannot give.

$server = stream_socket_server('tcp://127.0.0.1:' . (is_string($argv[1] ?? null) ? $argv[1] : '0'));

while ($server !== false && ($client = stream_socket_accept($server, -1)) !== false) {
    $path = explode(' ', (string) fgets($client))[1] ?? '';

    switch ($path) {
        case '/endless-headers':
            fwrite($client, "HTTP/1.1 200 OK\r\n");
            for ($i = 0; $i < 60 && @fwrite($client, "X-Header: $i\r\n") !== false; $i++) {
                usleep(50_000);
            }
            break;
        case '/large-headers':
            fwrite($client, "HTTP/1.1 200 OK\r\n");
            for ($i = 0; $i < 200 && @fwrite($client, 'X-Header: ' . str_repeat('a', 10_000) . "\r\n") !== false; $i++) {
                continue;
            }
            break;
        case '/chunks':
            fwrite($client, "HTTP/1.1 103 Early Hints\r\nLink: </a>\r\n\r\n");
            fwrite($client, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n");
            fwrite($client, "5;a=b\r\nhello\r\nC\r\n, \r\n0\r\n\r\nyou\r\n0\r\n\r\n");
            break;
        case '/cut-chunks':
            fwrite($client, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n");
            break;
        case '/cut':
            fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 10\r\n\r\nhello");
            break;
    }

    fclose($client);
}

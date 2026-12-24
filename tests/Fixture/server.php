<?php

declare(strict_types=1);

// Router of the local server started by UrlFetcherTest.

switch (strtok((string) $_SERVER['REQUEST_URI'], '?')) {
    case '/':
    case '//request':
    case '/request':
        header('Content-Type: application/json');
        echo json_encode([
            'uri'           => $_SERVER['REQUEST_URI'],
            'host'          => $_SERVER['HTTP_HOST'] ?? null,
            'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        ]);
        break;
    case '/redirect':
        header('Location: /request', true, 302);
        echo 'redirected';
        break;
    case '/large':
        echo str_repeat('a', 200_000);
        break;
    case '/slow':
        ob_end_flush();
        for ($i = 0; $i < 30; $i++) {
            echo 'a';
            flush();
            usleep(100_000);
        }
        break;
    default:
        http_response_code(404);
        echo 'not found';
}

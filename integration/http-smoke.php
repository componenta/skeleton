<?php

declare(strict_types=1);

// Run from the installed project, against its real public entry point.
$socket = stream_socket_server('tcp://127.0.0.1:0');
if ($socket === false || ($address = stream_socket_get_name($socket, false)) === false) {
    throw new RuntimeException('Cannot allocate a loopback port for the HTTP preset.');
}
fclose($socket);

$server = proc_open([PHP_BINARY, '-S', $address, '-t', 'public'], [1 => STDERR, 2 => STDERR], $pipes);
if (!is_resource($server)) {
    throw new RuntimeException('Cannot start the HTTP preset.');
}

try {
    $deadline = microtime(true) + 10;
    while (($probe = @stream_socket_client('tcp://' . $address, timeout: 0.2)) === false) {
        if (!proc_get_status($server)['running'] || microtime(true) >= $deadline) {
            throw new RuntimeException('HTTP preset did not start.');
        }
        usleep(50_000);
    }
    fclose($probe);

    foreach ([['GET', '/', 200], ['GET', '/missing-path', 404], ['POST', '/', 405], ['HEAD', '/', 405]] as [$method, $path, $status]) {
        $context = stream_context_create(['http' => [
            'method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
        ]]);
        $body = file_get_contents('http://' . $address . $path, context: $context);
        $headers = http_get_last_response_headers() ?? [];
        if ($body === false || !preg_match('~^HTTP/\S+ ' . $status . '\b~', $headers[0] ?? '')) {
            throw new RuntimeException("$method $path expected $status, received " . ($headers[0] ?? 'no response'));
        }
        if ($status === 200) {
            $valid = match ($argv[1] ?? null) {
                'html' => preg_grep('~^Content-Type:\s*text/html(?:;|$)~i', $headers)
                    && str_contains($body, '<h1>Componenta Skeleton</h1>'),
                'json' => preg_grep('~^Content-Type:\s*application/json(?:;|$)~i', $headers)
                    && json_decode($body, true, flags: JSON_THROW_ON_ERROR) === [
                        'status' => 'ok',
                        'message' => 'Componenta Framework skeleton is running.',
                    ],
                default => throw new InvalidArgumentException('Expected html or json.'),
            };
            if (!$valid) {
                throw new RuntimeException('Unexpected welcome page content or media type.');
            }
        }
        if ($status === 405 && !preg_grep('/^Allow:\s*GET\s*$/iD', $headers)) {
            throw new RuntimeException("$method $path expected Allow: GET.");
        }
        if ($method === 'HEAD' && $body !== '') {
            throw new RuntimeException('HEAD returned a response body.');
        }
    }
} finally {
    proc_terminate($server);
    proc_close($server);
}

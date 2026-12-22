<?php

declare(strict_types=1);

/**
 * A one-connection-at-a-time HTTPS server that asks for a client certificate,
 * for the mutual-TLS transport tests.
 *
 *     php tls-server.php <host:port> <server.pem> <server.key> <client-ca.pem>
 *
 * Every request is answered with JSON naming the client certificate's common
 * name, or null when the client sent none. A handshake that fails -- no
 * certificate, or one from another CA -- just closes the connection, which is
 * what a real server does.
 */

// $_SERVER['argv'] rather than $argv: the global is not defined in every SAPI
// and configuration, and static analysis treats it as possibly missing.
$arguments = $_SERVER['argv'] ?? null;

if (!is_array($arguments) || count($arguments) !== 5 || array_filter($arguments, is_string(...)) !== $arguments) {
    fwrite(STDERR, "usage: php tls-server.php <host:port> <server.pem> <server.key> <client-ca.pem>\n");
    exit(2);
}

[, $address, $certificate, $key, $ca] = array_values($arguments);

$context = stream_context_create(['ssl' => [
    'local_cert' => $certificate,
    'local_pk' => $key,
    'cafile' => $ca,
    'verify_peer' => true,
    'verify_peer_name' => false,
    'allow_self_signed' => false,
    'capture_peer_cert' => true,
]]);

$server = stream_socket_server('tcp://' . $address, $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if ($server === false) {
    fwrite(STDERR, $error . "\n");
    exit(1);
}

for (;;) {
    $connection = @stream_socket_accept($server, -1);

    if ($connection === false) {
        continue;
    }

    stream_set_timeout($connection, 5);

    if (@stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        fclose($connection);
        continue;
    }

    $head = '';

    while (!str_contains($head, "\r\n\r\n") && !feof($connection)) {
        $chunk = fread($connection, 8192);

        if ($chunk === false || $chunk === '') {
            break;
        }

        $head .= $chunk;
    }

    $peer = stream_context_get_options($connection)['ssl']['peer_certificate'] ?? null;
    $name = $peer === null ? null : (openssl_x509_parse($peer)['subject']['CN'] ?? null);
    $body = json_encode(['cn' => $name]);

    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen((string) $body) . "\r\nConnection: close\r\n\r\n" . $body);
    fclose($connection);
}

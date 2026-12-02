<?php

declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), PHP_EOL;

for ($attempt = 0; $attempt < 2; $attempt++) {
    $connection = stream_socket_accept($server, 5);
    if ($connection === false) {
        exit(1);
    }

    stream_set_timeout($connection, 5);
    $length = 0;
    while (($line = fgets($connection)) !== false && $line !== "\r\n") {
        if (stripos($line, 'Content-Length:') === 0) {
            $length = (int)substr($line, strlen('Content-Length:'));
        }
    }
    echo stream_get_contents($connection, $length), PHP_EOL;

    if ($attempt > 0) {
        fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    } elseif (function_exists('socket_import_stream')) {
        // Reset the connection after reading the request but before acknowledging it.
        $socket = socket_import_stream($connection);
        socket_set_option($socket, SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
    }
    fclose($connection);
}

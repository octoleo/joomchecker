<?php

declare(strict_types=1);

// One private, short-lived loopback fixture. Only test credentials reach this process.
[$script, $dir, $mode] = $argv;
$context = stream_context_create(['ssl' => [
    'local_cert' => "$dir/cert.pem",
    'local_pk' => "$dir/key.pem",
]]);
$scheme = $mode === 'plain' ? 'tcp' : 'tls';
$server = stream_socket_server("$scheme://127.0.0.1:0", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
echo stream_socket_get_name($server, false), "\n";

while ($client = stream_socket_accept($server, 10)) {
    stream_set_timeout($client, 5);
    if ($mode === 'https') {
        $headers = '';
        while ($line = fgets($client)) {
            if ($line === "\r\n") {
                break;
            }
            $headers .= $line;
        }
        $body = '';
        if (preg_match('/Content-Length: (\d+)/i', $headers, $size)) {
            $body = stream_get_contents($client, (int) $size[1]);
        }
        file_put_contents("$dir/requests", $headers . $body, FILE_APPEND);
        $reply = match (explode(' ', $headers)[1]) {
            '/start' => "302 Found\r\nLocation: /package\r\n\r\nredirect body",
            '/package' => "200 OK\r\n\r\nPK\x03\x04",
            '/webhook' => "202 Accepted\r\n\r\n",
            default => "400 Bad Request\r\n\r\nprivate error message",
        };
        fwrite($client, "HTTP/1.1 $reply");
    } else {
        fwrite($client, "220 test.example ESMTP\r\n");
        $data = false;
        while ($line = fgets($client)) {
            file_put_contents("$dir/requests", $line, FILE_APPEND);
            if ($line === "QUIT\r\n") {
                fwrite($client, "221 Bye\r\n");
                break;
            }
            if ($line === "DATA\r\n") {
                $data = true;
                fwrite($client, "354 Send message\r\n");
            } elseif ($line === ".\r\n" || !$data) {
                $data = false;
                fwrite($client, "250 OK\r\n");
            }
        }
    }
    fclose($client);
}

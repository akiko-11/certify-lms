<?php

declare(strict_types=1);

// This fixture binds to loopback only and never forwards or records a message.
$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(2);
}
echo stream_socket_get_name($server, false)."\n";
flush();

$socket = stream_socket_accept($server, 10);
if ($socket === false) {
    exit(3);
}
stream_set_timeout($socket, 5);
$mode = $argv[1];

if ($mode === 'permanent') {
    fwrite($socket, "550 synthetic-private-smtp-response\r\n");
    fclose($socket);

    exit(0);
}

fwrite($socket, "220 localhost test\r\n");
$data = false;
while (($line = fgets($socket)) !== false) {
    if ($data) {
        if ($line === ".\r\n") {
            if ($mode === 'success') {
                fwrite($socket, "250 accepted\r\n");
                echo "SMTP_ACCEPTED\n";
            } elseif ($mode === 'temporary') {
                fwrite($socket, "451 synthetic-private-smtp-response\r\n");
            }
            break;
        }

        continue;
    }

    if ($line === "DATA\r\n") {
        $data = true;
        fwrite($socket, "354 send data\r\n");
    } elseif ($line === "QUIT\r\n") {
        fwrite($socket, "221 closing\r\n");
        break;
    } else {
        fwrite($socket, "250 localhost\r\n");
    }
}

fclose($socket);
fclose($server);

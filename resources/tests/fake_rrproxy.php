<?php declare(strict_types=1);

// A stand-in for rr-proxy that answers every frame with ST_OK and an empty body (SMT_ROOT: the
// root given, 32 bytes of 0xab by default; SMT_UPDATE: the same 32 bytes, as the root a real one
// gives back), and writes each opcode it gets to a log, one hex byte per line. Serves any number of
// connections at once. Usage:
// php fake_rrproxy.php <socket> <log> [root hex] [root file]
// A root file, while it exists, holds the root (hex) instead: a test moves the root on with it. It
// may hold several, one a line, for the ranges one sync run commits: the first is given, and each
// BATCH_COMMIT drops it while another follows.

[, $sock, $log] = $argv;
$root = hex2bin($argv[3] ?? str_repeat('ab', 32));
$rootFile = $argv[4] ?? null;
@unlink($sock);
$server = stream_socket_server('unix://' . $sock, $errNo, $errStr);
if ($server === false) {
    fwrite(STDERR, "listen: $errStr\n");
    exit(1);
}
$clients = [];
while (true) {
    $read = [$server, ...$clients];
    $write = $except = null;
    if (stream_select($read, $write, $except, 3600) === false) {
        break;
    }
    foreach ($read as $conn) {
        if ($conn === $server) {
            if (($new = @stream_socket_accept($server, 0)) !== false) {
                $clients[(int)$new] = $new;
            }
            continue;
        }
        $header = fread($conn, 5);
        if ($header === false || strlen($header) !== 5) {
            fclose($conn);
            unset($clients[(int)$conn]);
            continue;
        }
        $left = unpack('N', substr($header, 1, 4))[1];
        while ($left > 0 && ($chunk = fread($conn, $left)) !== false && $chunk !== '') {
            $left -= strlen($chunk);
        }
        file_put_contents($log, sprintf("%02x\n", ord($header[0])), FILE_APPEND);
        $roots = $rootFile !== null && is_file($rootFile) ? preg_split('/\s+/', trim((string)file_get_contents($rootFile))) : null;
        if (in_array(ord($header[0]), [0x40, 0x42], true)) {
            $body = $roots !== null ? hex2bin($roots[0]) : $root;
        } else {
            $body = '';
        }
        if (ord($header[0]) === 0x21 && $roots !== null && count($roots) > 1) {
            file_put_contents($rootFile, implode("\n", array_slice($roots, 1)) . "\n");
        }
        fwrite($conn, "\x00" . pack('N', strlen($body)) . $body);
    }
}

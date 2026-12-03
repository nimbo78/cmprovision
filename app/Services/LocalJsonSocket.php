<?php

namespace App\Services;

class LocalJsonSocket
{
    /** One bounded JSON exchange with a fixed, package-owned Unix listener. */
    public static function request(string $path, #[\SensitiveParameter] array $payload, int $timeout, int $maxReply): ?array
    {
        $socket = @stream_socket_client('unix://'.$path, $errno, $error, 0.4);
        if (!$socket) return null;
        try {
            stream_set_timeout($socket, $timeout);
            $line = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
            for ($offset = 0, $length = strlen($line); $offset < $length; $offset += $written) {
                $written = @fwrite($socket, substr($line, $offset, 65536));
                if (!$written) return null;
            }
            $line = @fgets($socket, $maxReply + 2);
            if (!is_string($line) || !str_ends_with($line, "\n")) return null;
            $reply = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
            return is_array($reply) && is_bool($reply['ok'] ?? null) ? $reply : null;
        } catch (\JsonException) {
            return null;
        } finally {
            fclose($socket);
        }
    }
}

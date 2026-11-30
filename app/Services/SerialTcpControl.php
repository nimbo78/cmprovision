<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class SerialTcpControl
{
    private const HELPER = '/usr/lib/cmprovision/serial-web/serial_tcp_control.py';

    public function request(#[\SensitiveParameter] array $input): array
    {
        if (is_file(self::HELPER)) {
            try {
                $process = new Process(['sudo', '-n', self::HELPER]);
                $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
                $process->setTimeout(115);
                $process->run();
                $output = $process->getOutput();
                $response = strlen($output) <= 131072 ? json_decode($output, true) : null;
                if ($process->isSuccessful() && is_bool($response['ok'] ?? null)) {
                    return $response;
                }
            } catch (\Throwable) {
                // The input can contain an SSH console password.
            }
        }
        return ['ok' => false, 'error' => 'The station console controller is unavailable.'];
    }
}

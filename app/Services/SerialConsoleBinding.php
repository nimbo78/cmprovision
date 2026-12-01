<?php

namespace App\Services;

class SerialConsoleBinding
{
    public function __construct(private SerialTcpControl $control, private NetworkStatus $network) {}

    public function status(): array
    {
        $status = $this->control->request(['action' => 'status']);
        if ($status['ok']) {
            $current = $status['result'];
            $network = ($current['binding']['state'] ?? null) === 'unset' ? $this->network->read() : null;
            $status['result']['binding'] = $this->resolve($current, $network);
        }
        return $status;
    }

    public function resolve(array $status, ?array $network): array
    {
        $binding = $status['binding'] ?? ['state' => 'unset', 'pair' => null];
        if ($binding['state'] !== 'unset' || !$network || empty($network['uplink']['name'])
                || !empty($network['preferred_down']) || ($network['spare']['state'] ?? null) === 'active') {
            return $binding;
        }

        $links = array_column(array_filter([$network['uplink'], ...($network['backups'] ?? [])]), 'name');
        $candidates = array_values(array_filter($status['addresses'] ?? [],
            fn ($pair) => in_array($pair['interface'], $links, true)));
        if (count($candidates) === 1 && $candidates[0]['interface'] === $network['uplink']['name']) {
            return ['state' => 'selected', 'pair' => $candidates[0], 'source' => 'cmprovision'];
        }
        return $binding;
    }
}

<?php

namespace App\Services\Switch;

use App\Services\Snmp\SnmpClient;
use App\Services\Snmp\SnmpError;
use App\Support\ArpTable;
use Illuminate\Support\Carbon;

/**
 * One look at the switch for the Ports page: the physical ports with link and speed, the MAC
 * addresses learned on each (MacTable) and PoE where the switch tells it (Poe). Read only.
 */
class SwitchSnapshot
{
    private const INVENTORY_SECONDS = 1800;

    const OID_SYSDESCR = '.1.3.6.1.2.1.1.1';
    const OID_SYSNAME = '.1.3.6.1.2.1.1.5';
    const OID_SYSUPTIME = '.1.3.6.1.2.1.1.3';             // hundredths of a second
    const OID_IFLASTCHANGE = '.1.3.6.1.2.1.2.2.1.9';      // sysUpTime when the interface entered its current state
    /* MAC addresses kept per port: enough for modules and a few devices; an uplink keeps only its count */
    const MAC_KEEP = 64;
    const OID_IFDESCR = '.1.3.6.1.2.1.2.2.1.2';
    const OID_IFTYPE = '.1.3.6.1.2.1.2.2.1.3';
    const OID_IFSPEED = '.1.3.6.1.2.1.2.2.1.5';           // bit/s
    const OID_IFOPERSTATUS = '.1.3.6.1.2.1.2.2.1.8';      // 1 up, 2 down
    const OID_IFNAME = '.1.3.6.1.2.1.31.1.1.1.1';
    const OID_IFHIGHSPEED = '.1.3.6.1.2.1.31.1.1.1.15';   // Mbit/s
    const OID_IFCONNECTOR = '.1.3.6.1.2.1.31.1.1.1.17';   // 1 a physical connector, 2 none
    const OID_IFALIAS = '.1.3.6.1.2.1.31.1.1.1.18';
    /* ethernetCsmacd; old agents report fastEther(62) and fastEtherFX(69), some gigabitEthernet(117) */
    const ETHERNET_TYPES = [6, 62, 69, 117];
    /* What the switch is (identity()): standard objects that Cisco and Huawei both answer */
    const OID_BRIDGE_ADDRESS = '.1.3.6.1.2.1.17.1.1';      // dot1dBaseBridgeAddress: the base MAC
    const OID_IFPHYSADDRESS = '.1.3.6.1.2.1.2.2.1.6';      // ifPhysAddress: the MAC of each interface, SVIs too
    const OID_ENT_CLASS = '.1.3.6.1.2.1.47.1.1.1.1.5';     // entPhysicalClass: chassis(3), module(9)
    const OID_ENT_HW_REV = '.1.3.6.1.2.1.47.1.1.1.1.8';    // entPhysicalHardwareRev
    const OID_ENT_SERIAL = '.1.3.6.1.2.1.47.1.1.1.1.11';   // entPhysicalSerialNum
    const OID_ENT_MODEL = '.1.3.6.1.2.1.47.1.1.1.1.13';    // entPhysicalModelName
    /* What each port's connector is (media()) */
    const OID_ENT_NAME = '.1.3.6.1.2.1.47.1.1.1.1.7';      // entPhysicalName
    const OID_ENT_CONTAINED_IN = '.1.3.6.1.2.1.47.1.1.1.1.4';   // entPhysicalContainedIn

    protected $snmp, $macs, $poe, $neighbors, $id, $lastError;

    public function __construct(SnmpClient $snmp, MacTable $macs, ?Poe $poe = null, string $id = 'switch', ?Neighbors $neighbors = null)
    {
        $this->snmp = $snmp;
        $this->macs = $macs;
        $this->poe = $poe;
        $this->id = $id;
        $this->neighbors = $neighbors;
    }

    /* The switch of these settings (EthernetSwitch::config()), named by its address */
    public static function forConfig(array $config): self
    {
        $snmp = app(SnmpClient::class, ['config' => $config]);
        return new self($snmp, new MacTable($snmp, $config['method'] ?? 'auto', $config['detected'] ?? null), new Poe($snmp), (string) $config['host'],
            new Neighbors($snmp, (string) $config['host']));
    }

    /**
     * ['id', 'model', 'identity' => ['revision', 'serial', 'name', 'mac'] (null when the switch does not say),
     *  'taken_at' (unix time), 'duration' (seconds), 'mac_method', 'poe' (any PoE data),
     *  'ports' => [ifIndex => ['ifIndex', 'name', 'alias', 'up', 'link_up' (null if undetermined), 'speed' (Mbit/s as the switch reports
     *  it, also without a link; null when unknown), 'changed' (seconds in the current link state, null
     *  when unknown), 'macs' => the first MAC_KEEP, 'mac_count', 'poe' => Poe::read() entry or null,
     *  'neighbors' => what LLDP and CDP say about the devices on it (Neighbors)]],
     *  'discovery' => ['lldp' => bool, 'cdp' => ?bool] (whether the switch answers LLDP and CDP at all)].
     * Throws SnmpError when the switch does not answer or lists no interfaces or no Ethernet ports.
     */
    public function take(?array &$inventory = null): array
    {
        $started = microtime(true);
        $this->lastError = null;
        $oper = $this->column(self::OID_IFOPERSTATUS);
        $uptime = (int) $this->value(self::OID_SYSUPTIME.'.0');
        $now = Carbon::now()->getTimestamp();
        $refresh = $inventory === null || $now - $inventory['at'] >= self::INVENTORY_SECONDS
            || ($uptime > 0 && $uptime < $inventory['uptime'])
            || array_diff_key($oper, $inventory['oper_indexes'] ?? []);
        $c = $refresh ? $this->inventoryColumns() : $inventory['columns'];
        $ethernet = array_filter($c['type'], function ($type) { return in_array((int) $type, self::ETHERNET_TYPES, true); });
        $columns = $c;   // Keep the live columns out of the inventory.
        $c['oper'] = $oper;
        foreach (['high' => self::OID_IFHIGHSPEED, 'changed' => self::OID_IFLASTCHANGE] as $key => $oid)
            $c[$key] = $this->column($oid);
        $c['speed'] = $this->lacks($ethernet, $c['high'], true) ? $this->column(self::OID_IFSPEED) : [];
        // some agents say "no connector" for every interface: then the flag tells nothing
        $connectors = in_array(1, array_map('intval', $c['connector']), true);
        if ($refresh)
        {
            $classes = $this->column(self::OID_ENT_CLASS);
            $identity = $this->identity($classes);
        }
        else
            $identity = $inventory['identity'];

        $ports = $sockets = [];
        foreach ($c['type'] as $ifIndex => $type)
        {
            $present = (int) ($c['connector'][$ifIndex] ?? 2) === 1;
            if ($connectors && !$present)
                continue;   // no connector: a virtual interface
            $name = $this->text($c['name'][$ifIndex] ?? null);
            $name = $name !== '' ? $name : ($this->text($c['descr'][$ifIndex] ?? null) ?: 'port '.$ifIndex);
            $socket = HuaweiModel::socket($identity['model'], $name);
            // YunShan reports physical stack cages as other(1), as well as logical Stack-Port interfaces.
            $stack = ($socket[0] ?? null) === 'stack';
            if (!in_array((int) $type, self::ETHERNET_TYPES, true) && !($stack && (int) $type === 1 && $present))
                continue;
            $sockets[$ifIndex] = $socket[0] ?? null;
            $linkUp = match ((int) ($c['oper'][$ifIndex] ?? 0)) {
                1 => true,
                2, 6, 7 => false, // Down, absent or lower layer down.
                default => null,  // Missing, testing, unknown or dormant.
            };
            $ports[$ifIndex] = [
                'ifIndex' => $ifIndex,
                'name' => $name,
                'alias' => $this->text($c['alias'][$ifIndex] ?? null),
                'up' => $linkUp === true,
                'link_up' => $linkUp,
                'speed' => $this->speed($c['high'][$ifIndex] ?? null, $c['speed'][$ifIndex] ?? null),
                'changed' => $this->age($uptime, $c['changed'][$ifIndex] ?? null),
                'macs' => [],
                'mac_count' => 0,
                'poe' => null,
                'neighbors' => [],
            ];
            if ($stack)
                $ports[$ifIndex]['stack'] = true;
        }
        if (!$ports)
            throw new SnmpError('The switch lists no Ethernet ports (IF-MIB ifType 6, 62, 69 or 117)');

        $table = $this->macs->entries();
        $seen = [];
        foreach ($table['rows'] as $row)
        {
            $i = $row['ifIndex'];
            if (!isset($ports[$i]) || isset($seen[$i][$row['mac']]))
                continue;
            $seen[$i][$row['mac']] = true;
            if (++$ports[$i]['mac_count'] <= self::MAC_KEEP)
                $ports[$i]['macs'][] = $row['mac'];
        }

        $poe = $this->poe ? $this->poe->read(array_map(function ($port) { return $port['name']; }, $ports)) : [];
        foreach ($poe as $ifIndex => $entry)
            if (isset($ports[$ifIndex]) && !in_array($sockets[$ifIndex], ['stack', 'sfp', 'management'], true))
                $ports[$ifIndex]['poe'] = $entry;

        $seen = $this->neighbors ? $this->neighbors->read($ports) : ['ports' => [], 'discovery' => ['lldp' => false, 'cdp' => null]];
        // the neighbours were read a moment ago: a port that is down, or came up since, is not the port they were read on
        $age = max(0, Carbon::now()->getTimestamp() - (int) ($seen['at'] ?? Carbon::now()->getTimestamp()));
        foreach ($seen['ports'] as $ifIndex => $list)
            if (isset($ports[$ifIndex]) && $ports[$ifIndex]['up'] && !($ports[$ifIndex]['changed'] !== null && $ports[$ifIndex]['changed'] < $age))
                $ports[$ifIndex]['neighbors'] = $list;

        $parents = null;
        if ($refresh)
        {
            $inventory = ['at' => $now, 'columns' => $columns, 'identity' => $identity,
                'own_macs' => $this->ownMacs($identity['mac']), 'media' => $this->media($ports, $classes, $parents),
                'software' => HuaweiModel::supported($identity['model'])
                    ? (new HuaweiSwitchTelemetry($this->snmp))->software($identity['main_board']) : []];
        }
        $inventory['uptime'] = $uptime;
        $inventory['oper_indexes'] = array_fill_keys(array_keys($oper), true);
        $media = $inventory['media'];
        // A pluggable optic can appear or disappear without changing the connector inventory.
        if ($parents === null && array_filter(array_column($media, 'cage')))
            $parents = array_map('intval', $this->column(self::OID_ENT_CONTAINED_IN));
        foreach (array_keys($ports) as $ifIndex)
        {
            $connector = match ($sockets[$ifIndex]) {
                'management' => 'copper',
                'stack' => 'sfp',
                default => $sockets[$ifIndex],
            };
            $cage = $media[$ifIndex]['cage'] ?? null;
            $ports[$ifIndex] += ['media' => isset($media[$ifIndex]) ? $media[$ifIndex]['media'] : $connector,
                'transceiver' => $cage === null ? null : in_array($cage, $parents ?? [], true)];
        }

        $facts = $inventory['software'];
        if (HuaweiModel::supported($identity['model']))
            $facts += (new HuaweiSwitchTelemetry($this->snmp))->read($identity['main_board'], $identity['model']);

        return [
            'id' => $this->id,
            'model' => $identity['model'],
            'identity' => ['revision' => $identity['revision'], 'serial' => $identity['serial'], 'name' => $identity['name'], 'mac' => $identity['mac']],
            'own_macs' => $inventory['own_macs'],
            'taken_at' => Carbon::now()->getTimestamp(),
            'duration' => round(microtime(true) - $started, 3),
            'mac_method' => $table['method'],
            'poe' => (bool) array_filter(array_column($ports, 'poe')),
            'discovery' => $seen['discovery'],
            'ports' => $ports,
        ] + ($facts ? ['facts' => $facts] : []);
    }

    private function inventoryColumns(): array
    {
        $type = $this->column(self::OID_IFTYPE);
        if (!$type)
            throw new SnmpError($this->lastError ?: 'The switch lists no interfaces (IF-MIB ifType)');
        $name = $this->column(self::OID_IFNAME);
        $ethernet = array_filter($type, fn ($value) => in_array((int) $value, self::ETHERNET_TYPES, true));
        return ['type' => $type, 'name' => $name,
            'descr' => $this->lacks($ethernet, $name) ? $this->column(self::OID_IFDESCR) : [],
            'alias' => $this->column(self::OID_IFALIAS), 'connector' => $this->column(self::OID_IFCONNECTOR)];
    }

    /* The addresses the switch itself answers from: base MAC, its interfaces' (SVI and ports) and the ARP entry of its
       address. A neighbour's port towards it shows one of them, while the switch never lists them on its own ports */
    protected function ownMacs(?string $base): array
    {
        $macs = $base ? [$base] : [];
        foreach ($this->column(self::OID_IFPHYSADDRESS) as $value)
            if (is_string($value) && strlen($value) === 6 && trim($value, "\0") !== '')
                $macs[] = implode(':', str_split(bin2hex($value), 2));
        $arp = ArpTable::macOf($this->id);
        if ($arp)
            $macs[] = $arp;
        return array_values(array_unique($macs));
    }

    /** What the switch calls itself (sysName) and its base MAC, for the settings page; null for what it does not say.
        A silent switch throws */
    public function nameAndMac(): array
    {
        return ['name' => $this->value(self::OID_SYSNAME.'.0'), 'mac' => self::mac($this->value(self::OID_BRIDGE_ADDRESS.'.0', false))];
    }

    /* Six octets as php-snmp gives them, as "00:57:d2:97:a1:80"; null for zeros or anything else */
    protected static function mac($octets): ?string
    {
        return is_string($octets) && strlen($octets) === 6 && trim($octets, "\0") !== '' ? implode(':', str_split(bin2hex($octets), 2)) : null;
    }

    /* [index => value] of a one-index column; [] when the switch does not have it; a silent switch throws */
    protected function column(string $oid): array
    {
        try
        {
            $values = $this->snmp->walk($oid);
        }
        catch (SnmpError $e)
        {
            if ($e->timeout)
                throw $e;
            $this->lastError = $e->getMessage();
            return [];
        }
        $column = [];
        foreach ($values as $key => $value)
            $column[(int) substr(strrchr($key, '.'), 1)] = $value;
        return $column;
    }

    /* Whether some Ethernet interface has no value in this column: empty text, or no positive number */
    protected function lacks(array $ethernet, array $column, bool $numeric = false): bool
    {
        foreach (array_keys($ethernet) as $ifIndex)
        {
            $value = $column[$ifIndex] ?? null;
            if ($numeric ? (int) $value <= 0 : trim((string) $value) === '')
                return true;
        }
        return false;
    }

    /* Seconds since the interface entered its current state: sysUpTime minus ifLastChange, both in hundredths */
    protected function age(int $uptime, $changed): ?int
    {
        if ($changed === null || $uptime <= 0 || (int) $changed > $uptime)
            return null;
        return intdiv($uptime - (int) $changed, 100);
    }

    protected function speed($high, $speed): ?int
    {
        if ((int) $high > 0)
            return (int) $high;
        if ((int) $speed > 0 && (int) $speed < 4294967295)
            return (int) round((int) $speed / 1000000);
        return null;
    }

    protected function text($value): string
    {
        return trim((string) $value);
    }

    /* What the switch says it is: the chassis in ENTITY-MIB (model, hardware revision, serial; Huawei may keep the
       serial on its main board instead), the base MAC in BRIDGE-MIB and sysName. What it does not say stays null;
       without a chassis model the first line of sysDescr names it (model()) */
    protected function identity(array $classes): array
    {
        $chassis = array_search(3, array_map('intval', $classes), true);
        $board = $model = $revision = $serial = null;
        if ($chassis !== false)
        {
            $model = $this->value(self::OID_ENT_MODEL.'.'.$chassis);
            $revision = $this->value(self::OID_ENT_HW_REV.'.'.$chassis);
            $serial = $this->value(self::OID_ENT_SERIAL.'.'.$chassis);
            $family = $model ?? $this->value(self::OID_ENT_NAME.'.'.$chassis);
            if (in_array($family, ['CloudEngine S5735I-S-V2', 'CloudEngine S5735-S-V2'], true))
            {
                $model = $family;
                $board = $this->fixedBoard($classes, $serial, $family);
                if ($board !== null)
                {
                    $model = $board['model'];
                    $revision ??= $this->value(self::OID_ENT_HW_REV.'.'.$board['index']);
                }
            }
            if ($serial === null)
            {
                $serials = $this->column(self::OID_ENT_SERIAL);
                foreach ($classes as $index => $class)
                    if ((int) $class === 9 && $this->text($serials[$index] ?? '') !== '')
                    {
                        $serial = $this->text($serials[$index]);
                        break;
                    }
            }
            $model ??= $this->model();
            if ($board === null && HuaweiModel::supported($model))
                $board = $this->fixedBoard($classes, $serial, $model);
        }
        $mac = $this->value(self::OID_BRIDGE_ADDRESS.'.0', false);   // six octets as they are (SNMP_VALUE_PLAIN)
        return [
            'model' => $model ?? $this->model(),
            'revision' => $revision,
            'serial' => $serial,
            'name' => $this->value(self::OID_SYSNAME.'.0'),
            'mac' => self::mac($mac),
            'main_board' => isset($board['index']) ? (int) $board['index'] : null,
        ];
    }

    /* YunShan reports the family on the chassis and the exact product on its board. VRP reports
       the product in sysDescr and the sensors on MPU Board 0. Require a unique serial match. */
    protected function fixedBoard(array $classes, ?string $serial, string $model): ?array
    {
        if ($serial === null || count(array_keys(array_map('intval', $classes), 3, true)) !== 1)
            return null;

        $serials = $this->column(self::OID_ENT_SERIAL);
        $board = null;
        foreach ($classes as $index => $class)
        {
            if ((int) $class !== 9 || $this->text($serials[$index] ?? '') !== $serial)
                continue;
            $name = $this->value(self::OID_ENT_NAME.'.'.$index);
            if ($board !== null)
                return null;
            if ($model === HuaweiModel::S5731_S48P4X && $name === 'MPU Board 0')
                $product = $model;
            elseif ($model === 'CloudEngine S5735I-S-V2' && preg_match('/^(S5735I-S[A-Z0-9-]+-V2) \d+$/D', $name ?? '', $match))
                $product = $match[1];
            elseif ($model === 'CloudEngine S5735-S-V2' && $name === HuaweiModel::S5735_S48P4XE_V2.' 1')
                $product = HuaweiModel::S5735_S48P4XE_V2;
            elseif ($model !== HuaweiModel::S5731_S48P4X && $name === $model.' 1')
                $product = $model;
            else
                return null;
            $board = ['index' => $index, 'model' => $product];
        }
        return $board;
    }

    /* [ifIndex => ['media' => copper|sfp|combo, 'cage' => entity id|null]] as Cisco lists its connectors in ENTITY-MIB:
       an SFP cage is a container named after its port ("GigabitEthernet0/11 Container"), a combo port has its RJ45
       port entity beside such a container, and whatever sits in a container is a transceiver. Only a switch that names
       some cage this way tells copper from cages; for any other the connectors stay unknown ([]) */
    protected function media(array $ports, array $classes, ?array &$parents): array
    {
        if (!in_array(5, array_map('intval', $classes), true))
            return [];
        $names = $this->column(self::OID_ENT_NAME);
        $cages = [];
        foreach ($classes as $entity => $class)
            if ((int) $class === 5 && preg_match('/^(.*\S)\s+Container$/i', $this->text($names[$entity] ?? ''), $m))
            {
                $of = array_keys(array_filter($ports, function ($port) use ($m) { return self::names($m[1], $port['name']); }));
                if (count($of) === 1)
                    $cages[$of[0]] = $entity;
            }
        if (!$cages)
            return [];

        $parents = array_map('intval', $this->column(self::OID_ENT_CONTAINED_IN));
        $stands = [];   // ifIndex => the entities that stand for it
        foreach ($this->aliases() as $entity => $ifIndex)
            $stands[$ifIndex][] = $entity;
        $media = [];
        foreach (array_keys($ports) as $ifIndex)
        {
            $cage = $cages[$ifIndex] ?? null;
            $own = $stands[$ifIndex] ?? [];
            if ($cage === null)
            {
                $media[$ifIndex] = ['media' => $own ? 'copper' : null, 'cage' => null];
                continue;
            }
            $outside = array_filter($own, function ($entity) use ($parents, $cage) { return ($parents[$entity] ?? 0) !== $cage; });
            $media[$ifIndex] = ['media' => $outside ? 'combo' : 'sfp', 'cage' => $cage];
        }
        return $media;
    }

    /* [entity => ifIndex] from entAliasMappingIdentifier; a silent switch throws */
    protected function aliases(): array
    {
        try
        {
            $rows = $this->snmp->walk(Poe::OID_ENT_ALIAS);
        }
        catch (SnmpError $e)
        {
            if ($e->timeout)
                throw $e;
            return [];
        }
        $aliases = [];
        foreach ($rows as $key => $target)
            if (preg_match('/\.2\.2\.1\.1\.(\d+)$/', (string) $target, $m))   // ifIndex of IF-MIB
                $aliases[(int) explode('.', substr($key, strlen(Poe::OID_ENT_ALIAS) + 1))[0]] = (int) $m[1];
        return $aliases;
    }

    /* "GigabitEthernet0/11" names the port "Gi0/11": the same name, or one that starts with the port's letters and ends
       with the same numbers */
    protected static function names(string $entity, string $port): bool
    {
        if (strcasecmp($entity, $port) === 0)
            return true;
        if (!preg_match('/^[a-z]+/i', $port, $letters) || stripos($entity, $letters[0]) !== 0)
            return false;
        return preg_match('#(\d+(?:/\d+)*)$#', $entity, $a) === 1 && preg_match('#(\d+(?:/\d+)*)$#', $port, $b) === 1 && $a[1] === $b[1];
    }

    /* One object's value; null when the switch does not have it or it is empty text. A silent switch throws */
    protected function value(string $oid, bool $text = true)
    {
        try
        {
            $value = $this->snmp->get($oid);
        }
        catch (SnmpError $e)
        {
            if ($e->timeout)
                throw $e;
            return null;
        }
        if (!$text)
            return $value;
        $value = $this->text($value);
        return $value !== '' ? $value : null;
    }

    /* The first line of sysDescr, otherwise sysName, otherwise the address */
    protected function model(): string
    {
        foreach ([self::OID_SYSDESCR, self::OID_SYSNAME] as $oid)
            foreach ($this->column($oid) as $value)
            {
                $lines = preg_split('/[\r\n]+/', trim((string) $value));
                if ($lines[0] !== '')
                    return mb_substr(trim($lines[0]), 0, 80);
            }
        return $this->id;
    }
}

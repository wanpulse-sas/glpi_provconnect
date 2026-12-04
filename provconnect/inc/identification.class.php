<?php

/** Identification values and AND-based matching indexes; no persistence or network access. */
final class PluginProvconnectIdentification
{
    public const FIELDS = ['hostname' => 'Machine name', 'mac' => 'MAC address', 'serial' => 'BIOS serial number'];

    public static function criteria(array $fields): array
    {
        if ($fields === [] || array_filter($fields, static function ($field): bool {
            return !is_string($field) || !array_key_exists($field, self::FIELDS);
        }) !== []) {
            throw new InvalidArgumentException(__('Select at least one supported identification field.', 'provconnect'));
        }
        return array_values(array_intersect(array_keys(self::FIELDS), $fields));
    }

    public static function values(array $item, string $field): array
    {
        if ($field === 'mac') {
            $values = is_array($item['mac'] ?? null) ? $item['mac'] : preg_split('/[;,\s]+/', $item['mac'] ?? '');
            $result = [];
            foreach ($values as $value) {
                if (!is_string($value)) {
                    continue;
                }
                $mac = strtolower(str_replace([':', '-', '.'], '', trim($value)));
                if (strlen($mac) === 12 && ctype_xdigit($mac) && $mac !== '000000000000' && $mac !== 'ffffffffffff') {
                    $result[$mac] = $mac;
                }
            }
            return array_values($result);
        }
        $value = $field === 'hostname' ? strtolower(trim($item['hostname'] ?? $item['name'] ?? '')) : strtolower(trim($item['serial'] ?? ''));
        if ($value === '' || ($field === 'serial' && (in_array($value, ['unknown', 'none', 'default string', 'to be filled by o.e.m.', 'not specified', 'system serial number'], true)
            || preg_match('/^0+$/', $value)))) {
            return [];
        }
        return [$value];
    }

    public static function agrees(array $device, array $computer, array $criteria): bool
    {
        foreach (self::criteria($criteria) as $field) {
            if (array_intersect(self::values($device, $field), self::values($computer, $field)) === []) {
                return false;
            }
        }
        return true;
    }

    public static function index(array $items, array $criteria, string $key): array
    {
        $index = [];
        foreach ($items as $item) {
            foreach ($criteria as $field) {
                foreach (self::values($item, $field) as $value) {
                    $index[$field][$value][$item[$key]] = true;
                }
            }
        }
        return $index;
    }

    public static function candidates(array $item, array $index, array $criteria): array
    {
        $result = null;
        foreach ($criteria as $field) {
            $matches = [];
            foreach (self::values($item, $field) as $value) {
                $matches += $index[$field][$value] ?? [];
            }
            $result = $result === null ? $matches : array_intersect_key($result, $matches);
        }
        return array_keys($result ?? []);
    }
}

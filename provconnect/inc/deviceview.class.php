<?php

/** Display filtering only; matching always uses the complete device collection. */
final class PluginProvconnectDeviceview
{
    public const STATUSES = ['Ready', 'Ambiguous', 'Conflict', 'Unmatched', 'Excluded', 'Linked'];
    public const SORTS = ['potential' => 'Potential matches first, then name', 'name' => 'Device name (A–Z)'];

    public static function contains(string $text, string $search): bool
    {
        return $search === '' || mb_stripos($text, $search, 0, 'UTF-8') !== false;
    }

    public static function rows(array $rows, string $search, string $status, string $sort): array
    {
        $rows = array_values(array_filter($rows, static function (array $row) use ($search, $status): bool {
            $text = implode(' ', [$row['hostname'], $row['ip'], $row['mac'], $row['serial'], $row['guid'],
                $row['computer']['name'] ?? '']);
            return ($status === '' || $row['status'] === $status) && self::contains($text, $search);
        }));
        $priority = array_flip(self::STATUSES);
        usort($rows, static function (array $left, array $right) use ($sort, $priority): int {
            if ($sort !== 'name') {
                $statusOrder = ($priority[$left['status']] ?? count($priority)) <=> ($priority[$right['status']] ?? count($priority));
                if ($statusOrder !== 0) {
                    return $statusOrder;
                }
            }
            $nameOrder = strnatcasecmp($left['hostname'], $right['hostname']);
            return $nameOrder !== 0 ? $nameOrder : strcmp($left['guid'], $right['guid']);
        });
        return $rows;
    }
}

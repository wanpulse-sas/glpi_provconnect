<?php

/** Display filtering only; matching always uses the complete device collection. */
final class PluginProvconnectDeviceview
{
    public const STATUSES = ['Ready', 'Ambiguous', 'Conflict', 'Unmatched', 'Excluded', 'Linked'];
    public const DEFAULT_STATUSES = ['Unmatched', 'Ambiguous', 'Conflict'];
    public const SORTS = ['potential' => 'Potential matches first, then name', 'name' => 'Device name (A–Z)'];

    public static function statusDescriptions(): array
    {
        return [
            'Ready' => __('A unique GLPI computer is ready to be associated.', 'provconnect'),
            'Ambiguous' => __('Several devices or computers satisfy the identification criteria.', 'provconnect'),
            'Conflict' => __('An existing association or a failed update needs review.', 'provconnect'),
            'Unmatched' => __('No GLPI computer matches the selected identification criteria.', 'provconnect'),
            'Excluded' => __('Automatic matching is disabled for this device.', 'provconnect'),
            'Linked' => __('This device is already associated with a GLPI computer.', 'provconnect'),
        ];
    }

    public static function contains(string $text, string $search): bool
    {
        return $search === '' || mb_stripos($text, $search, 0, 'UTF-8') !== false;
    }

    public static function selectedStatuses($input, bool $submitted): array
    {
        if ($input === null) {
            return $submitted ? [] : self::DEFAULT_STATUSES;
        }
        $requested = is_array($input) ? $input : [$input];
        return array_values(array_filter(self::STATUSES, static fn(string $status): bool => in_array($status, $requested, true)));
    }

    public static function searchText(array $row): string
    {
        return implode(' ', [$row['hostname'], $row['ip'], $row['mac'], $row['serial'], $row['guid'], $row['computer']['name'] ?? '']);
    }

    public static function actions(array $row): array
    {
        $actions = $row['matching_excluded'] ? ['allow_matching'] : ['exclude'];
        if ($row['linked_computer_id'] === 0) {
            return $actions;
        }
        if ($row['status'] !== 'Linked') {
            return [];
        }
        return $row['matching_excluded'] ? ['unlink_and_exclude', 'allow_matching'] : ['unlink_and_exclude'];
    }

    public static function rows(array $rows, string $search, array $statuses, string $sort): array
    {
        $rows = array_values(array_filter($rows, static function (array $row) use ($search, $statuses): bool {
            return in_array($row['status'], $statuses, true) && self::contains(self::searchText($row), $search);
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

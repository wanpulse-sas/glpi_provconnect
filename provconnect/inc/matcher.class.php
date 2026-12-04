<?php

require_once __DIR__ . '/identification.class.php';

/** Pure matching decisions, shared by preview and synchronization. */
final class PluginProvconnectMatcher
{
    public static function plan(array $devices, array $computers, array $links, string $source, array $criteria = ['hostname'], array $exclusions = []): array
    {
        $criteria = PluginProvconnectIdentification::criteria($criteria);
        $computerIndex = PluginProvconnectIdentification::index($computers, $criteria, 'id');
        $candidates = array_filter($devices, static fn(array $device) => !isset($exclusions[$device['guid']]));
        $deviceIndex = PluginProvconnectIdentification::index($candidates, $criteria, 'guid');
        $guids = [];
        $computerIds = [];
        foreach ($computers as $computer) {
            $computerIds[(int) $computer['id']] = $computer;
            $guid = strtolower(trim($computer['provconnect'] ?? ''));
            if ($guid !== '') {
                $guids[$guid][] = $computer;
            }
        }
        $byAgent = [];
        $byComputer = [];
        foreach ($links as $link) {
            $byComputer[(int) $link['computers_id']] = $link;
            if ($link['source_hash'] === $source) {
                $byAgent[$link['agent_identifier']] = $link;
            }
        }
        $results = [];
        foreach ($devices as $device) {
            $link = $byAgent[$device['guid']] ?? null;
            $device['linked_computer_id'] = (int) ($link['computers_id'] ?? 0);
            $device['matching_excluded'] = isset($exclusions[$device['guid']]);
            if ($device['matching_excluded'] && $link === null) {
                $results[] = array_merge($device, self::result('Excluded', __('Excluded from automatic matching.', 'provconnect')));
                continue;
            }
            $match = self::candidate($device, $guids, $computerIds, $byAgent);
            if ($match === null) {
                $match = self::identify($device, $computerIds, $computerIndex, $deviceIndex, $criteria);
            }
            $computer = $match['computer'];
            if ($computer !== null) {
                $reserved = $byComputer[(int) $computer['id']] ?? null;
                $legacy = strtolower(trim($computer['provconnect'] ?? ''));
                if (($reserved !== null && ($reserved['source_hash'] !== $source || $reserved['agent_identifier'] !== $device['guid']))
                    || ($legacy !== '' && $legacy !== $device['guid'])) {
                    $match = self::result('Conflict', __('This computer already has a different association.', 'provconnect'));
                }
            }
            $results[] = array_merge($device, $match);
        }
        return $results;
    }

    public static function hostname(string $name): string
    {
        // Preserve domains: PC01 and PC01.example.test are not assumed to be the same device.
        return strtolower(trim($name));
    }

    private static function candidate(array $device, array $guids, array $computers, array $links): ?array
    {
        if (isset($links[$device['guid']])) {
            $computer = $computers[(int) $links[$device['guid']]['computers_id']] ?? null;
            return $computer === null
                ? self::result('Conflict', __('The existing association is outside this entity, deleted or unavailable.', 'provconnect'))
                : self::result('Linked', ($links[$device['guid']]['match_method'] ?? '') === 'manual' ? __('Manual association.', 'provconnect') : __('Existing association.', 'provconnect'), $computer, 'existing');
        }
        $legacy = $guids[$device['guid']] ?? [];
        if (count($legacy) > 1) {
            return self::result('Conflict', __('More than one computer has this agent identifier.', 'provconnect'));
        }
        if (count($legacy) === 1) {
            return self::result('Ready', __('Existing agent identifier.', 'provconnect'), $legacy[0], 'guid');
        }
        return null;
    }

    private static function identify(array $device, array $computers, array $computerIndex, array $deviceIndex, array $criteria): array
    {
        foreach ($criteria as $field) {
            if (PluginProvconnectIdentification::values($device, $field) === []) {
                return self::result('Unmatched', sprintf(__('Missing or invalid %s.', 'provconnect'), __(PluginProvconnectIdentification::FIELDS[$field], 'provconnect')));
            }
        }
        $ids = PluginProvconnectIdentification::candidates($device, $computerIndex, $criteria);
        if (count($ids) > 1) {
            return self::result('Ambiguous', __('More than one GLPI computer satisfies every selected criterion.', 'provconnect'));
        }
        if ($ids === []) {
            return self::result('Unmatched', __('No computer satisfies every selected criterion in this entity.', 'provconnect'));
        }
        $computer = $computers[$ids[0]];
        if (count(PluginProvconnectIdentification::candidates($computer, $deviceIndex, $criteria)) !== 1) {
            return self::result('Ambiguous', __('More than one ProvConnect device satisfies these criteria for the computer.', 'provconnect'));
        }
        return self::result('Ready', __('All selected identification fields match uniquely.', 'provconnect'), $computer, 'criteria');
    }

    private static function result(string $status, string $reason, ?array $computer = null, string $method = ''): array
    {
        return ['status' => $status, 'reason' => $reason, 'computer' => $computer, 'method' => $method];
    }
}

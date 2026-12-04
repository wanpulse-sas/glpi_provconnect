<?php

final class PluginProvconnectDevices
{
    public const TABLE = 'glpi_plugin_provconnect_links';
    public const LEGACY_TABLE = 'glpi_plugin_provconnect_legacyidentifiers';
    public const MATCHING_STATUS_ACTIONS = ['exclude', 'allow_matching', 'unlink_and_exclude'];

    public static function list(bool $apply, ?array $manual = null, ?array $statusChange = null): array
    {
        global $DB;
        $entity = (int) Session::getActiveEntity();
        if (!$apply && $manual === null && $statusChange === null) {
            return self::process($entity, false, null);
        }

        $settings = PluginProvconnectConfig::credentials();
        $source = hash('sha256', $settings['server_url']);
        $devices = PluginProvconnectConnection::devices($settings);
        $lock = self::matchingLock($source);
        if (!$DB->getLock($lock)) {
            throw new PluginProvconnectException(__('Another device matching run is already in progress.', 'provconnect'));
        }
        try {
            return self::process($entity, $apply, $manual, $devices, $source, $statusChange);
        } finally {
            $DB->releaseLock($lock);
        }
    }

    public static function matchingLock(string $source): string
    {
        return 'pcmatch:' . substr($source, 0, 20);
    }

    private static function process(int $entity, bool $apply, ?array $manual, ?array $devices = null, ?string $expectedSource = null, ?array $statusChange = null): array
    {
        global $DB;
        $settings = PluginProvconnectConfig::credentials();
        $devices = $devices ?? PluginProvconnectConnection::devices($settings);
        // Include the origin and application path so different managers cannot share mappings.
        $source = hash('sha256', $settings['server_url']);
        if ($expectedSource !== null && !hash_equals($expectedSource, $source)) {
            throw new PluginProvconnectException(__('The configured manager changed during synchronization. No associations were changed.', 'provconnect'));
        }
        if (!$DB->tableExists(self::TABLE)) {
            throw new PluginProvconnectException(__('Update and enable the proVconnect plugin in Setup > Plugins first.', 'provconnect'));
        }
        if ($statusChange !== null) {
            if ($statusChange['source'] !== $source || !in_array($statusChange['guid'], array_column($devices, 'guid'), true)) {
                throw new PluginProvconnectException(__('The selected device is no longer visible to the API account. Reload the page and try again.', 'provconnect'));
            }
            self::changeMatchingStatus($source, $entity, $statusChange);
        }
        $computers = self::computers($entity);
        $criteria = self::criteria($entity);
        $links = iterator_to_array($DB->request(['FROM' => self::TABLE]), false);
        $plan = PluginProvconnectMatcher::plan($devices, $computers, $links, $source, $criteria, self::matchingExclusions($source));
        if ($manual !== null) {
            $plan = self::manual($plan, $computers, $manual, $source, $entity);
        }
        if ($apply) {
            foreach ($plan as &$row) {
                if ($row['computer'] !== null) {
                    $row['criteria'] = $criteria;
                    self::apply($row, $source, $entity);
                }
            }
            unset($row);
        }
        return $plan;
    }

    public static function computers(int $entity): array
    {
        global $DB;
        $computers = iterator_to_array($DB->request([
            'SELECT' => ['id', 'name', 'entities_id', 'serial'], 'FROM' => 'glpi_computers',
            'WHERE' => ['entities_id' => $entity, 'is_deleted' => 0, 'is_template' => 0], 'ORDER' => ['name', 'id'],
        ]), false);
        $macs = [];
        $legacy = [];
        foreach ($DB->request(['FROM' => self::LEGACY_TABLE]) as $identifier) {
            $legacy[(int) $identifier['computers_id']] = $identifier['agent_identifier'];
        }
        foreach ($DB->request([
            'SELECT' => ['glpi_networkports.items_id', 'glpi_networkports.mac'], 'FROM' => 'glpi_networkports',
            'INNER JOIN' => ['glpi_computers' => ['ON' => ['glpi_networkports' => 'items_id', 'glpi_computers' => 'id']]],
            'WHERE' => ['glpi_networkports.itemtype' => 'Computer', 'glpi_networkports.is_deleted' => 0,
                'glpi_computers.entities_id' => $entity, 'glpi_computers.is_deleted' => 0, 'glpi_computers.is_template' => 0],
        ]) as $port) {
            $macs[(int) $port['items_id']][] = $port['mac'];
        }
        foreach ($computers as &$computer) {
            $computer['mac'] = $macs[(int) $computer['id']] ?? [];
            $computer['provconnect'] = $legacy[(int) $computer['id']] ?? '';
        }
        unset($computer);
        return $computers;
    }

    private static function criteriaKey(int $entity): string
    {
        $stored = Config::getConfigurationValues('plugin:provconnect', ['server_url']);
        return 'matching_' . hash('sha256', $stored['server_url'] ?? '') . '_' . $entity;
    }

    public static function criteria(int $entity): array
    {
        $key = self::criteriaKey($entity);
        $stored = Config::getConfigurationValues('plugin:provconnect', [$key]);
        if (!isset($stored[$key])) {
            return ['hostname'];
        }
        $fields = json_decode($stored[$key], true);
        if (!is_array($fields)) {
            throw new PluginProvconnectException(__('Saved matching criteria are invalid. Save a new selection.', 'provconnect'));
        }
        return PluginProvconnectIdentification::criteria($fields);
    }

    public static function saveCriteria(array $fields, int $entity): void
    {
        $fields = PluginProvconnectIdentification::criteria($fields);
        Config::setConfigurationValues('plugin:provconnect', [self::criteriaKey($entity) => json_encode($fields)]);
    }

    public static function matchingExclusions(string $source): array
    {
        $key = self::matchingExclusionsKey($source);
        $stored = Config::getConfigurationValues('plugin:provconnect', [$key]);
        $exclusions = json_decode($stored[$key] ?? '{}', true);
        return is_array($exclusions) ? array_filter($exclusions, static fn($exclude) => $exclude === true) : [];
    }

    private static function matchingExclusionsKey(string $source): string
    {
        return 'matching_exclusions_' . $source;
    }

    private static function changeMatchingStatus(string $source, int $entity, array $change): void
    {
        global $DB;
        $lock = 'pcinventory:' . substr($source, 0, 20);
        if (!$DB->getLock($lock)) {
            throw new PluginProvconnectException(__('Another inventory import is running.', 'provconnect'));
        }
        try {
            $link = self::matchingStatusLink($source, $entity, $change);
            $exclusions = self::matchingExclusions($source);
            if ($change['action'] === 'allow_matching') {
                unset($exclusions[$change['guid']]);
            } else {
                $exclusions[$change['guid']] = true;
            }

            $DB->beginTransaction();
            try {
                Config::setConfigurationValues('plugin:provconnect', [self::matchingExclusionsKey($source) => json_encode($exclusions, JSON_THROW_ON_ERROR)]);
                if (self::matchingExclusions($source) !== $exclusions) {
                    throw new RuntimeException('Unable to save the ProvConnect matching status.');
                }
                if ($change['action'] === 'unlink_and_exclude' && !$DB->delete(self::TABLE, ['id' => (int) $link['id']])) {
                    throw new RuntimeException('Unable to remove the ProvConnect link.');
                }
                $DB->commit();
            } catch (Throwable $exception) {
                $DB->rollBack();
                throw $exception;
            }
        } finally {
            $DB->releaseLock($lock);
        }
    }

    private static function matchingStatusLink(string $source, int $entity, array $change): ?array
    {
        global $DB;
        $links = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['source_hash' => $source, 'agent_identifier' => $change['guid']]]);
        $link = iterator_to_array($links, false)[0] ?? null;
        $computerId = (int) ($link['computers_id'] ?? 0);
        if ($computerId !== $change['computer_id'] || ($change['action'] === 'unlink_and_exclude' && $computerId === 0)
            || ($change['action'] === 'exclude' && $computerId !== 0)) {
            throw new PluginProvconnectException(__('The device association changed. Reload the page and try again.', 'provconnect'));
        }
        if ($computerId > 0) {
            $computer = new Computer();
            if (!$computer->can($computerId, UPDATE) || (int) $computer->fields['entities_id'] !== $entity
                || !empty($computer->fields['is_deleted']) || !empty($computer->fields['is_template'])) {
                throw new PluginProvconnectException(__('The associated GLPI computer is unavailable or cannot be updated in the active entity.', 'provconnect'));
            }
        }
        return $computerId === 0 ? null : $link;
    }

    private static function manual(array $plan, array $computers, array $selection, string $source, int $entity): array
    {
        $computer = null;
        foreach ($computers as $candidate) {
            if ((int) $candidate['id'] === $selection['computer_id']) {
                $computer = $candidate;
                break;
            }
        }
        if ($computer === null) {
            throw new PluginProvconnectException(__('Choose an existing computer in the active entity.', 'provconnect'));
        }
        foreach ($plan as &$row) {
            if ($row['guid'] === $selection['guid']) {
                $row['computer'] = $computer;
                $row['method'] = 'manual';
                $row['replace_previous_manager'] = ($selection['replace_previous_manager'] ?? false) === true;
                $row['reason'] = __('Manual association.', 'provconnect');
                self::apply($row, $source, $entity);
                unset($row);
                return $plan;
            }
        }
        unset($row);
        throw new PluginProvconnectException(__('The selected device is no longer visible to the API account.', 'provconnect'));
    }

    private static function apply(array &$row, string $source, int $entity): void
    {
        global $DB;
        $id = (int) $row['computer']['id'];
        $lock = 'pcd:' . $id;
        if (!$DB->getLock($lock)) {
            $row['status'] = 'Conflict';
            $row['reason'] = __('Another synchronization is updating this computer. Refresh and try again.', 'provconnect');
            $row['computer'] = null;
            return;
        }
        try {
            $DB->beginTransaction();
            $computer = new Computer();
            if (!$computer->getFromDB($id) || !$computer->can($id, UPDATE)
                || (int) $computer->fields['entities_id'] !== $entity
                || $computer->fields['is_deleted'] || $computer->fields['is_template']) {
                throw new RuntimeException(__('The computer is unavailable or cannot be updated.', 'provconnect'));
            }
            $fields = $computer->fields;
            $fields['provconnect'] = '';
            foreach ($DB->request(['FROM' => self::LEGACY_TABLE, 'WHERE' => ['computers_id' => $id]]) as $legacy) {
                $fields['provconnect'] = $legacy['agent_identifier'];
            }
            $replaced = self::replacePreviousManager($row, $source, $fields);
            self::checkAssociation($row, $source, $fields);
            $existing = iterator_to_array($DB->request([
                'FROM' => self::TABLE, 'WHERE' => ['source_hash' => $source, 'agent_identifier' => $row['guid']],
            ]), false);
            if ($existing === [] && !$DB->insert(self::TABLE, [
                'source_hash' => $source, 'agent_identifier' => $row['guid'], 'computers_id' => $id, 'match_method' => $row['method'],
            ])) {
                throw new RuntimeException(__('Unable to save the association.', 'provconnect'));
            }
            if ($existing !== [] && $row['method'] === 'manual'
                && !$DB->update(self::TABLE, ['match_method' => 'manual'], ['source_hash' => $source, 'agent_identifier' => $row['guid']])) {
                throw new RuntimeException(__('Unable to save the association.', 'provconnect'));
            }
            if (!$DB->delete(self::LEGACY_TABLE, ['computers_id' => $id])) {
                throw new RuntimeException(__('Unable to retire the imported legacy identifier.', 'provconnect'));
            }
            if ($existing === [] || $replaced) {
                Config::setConfigurationValues('plugin:provconnect', ['association_revision' => bin2hex(random_bytes(16))]);
            }
            $DB->commit();
            $row['status'] = 'Linked';
            $row['linked_computer_id'] = $id;
            if ($replaced) {
                $row['reason'] = __('Manual association. Replaced the association from the previous manager.', 'provconnect');
            }
        } catch (Throwable $exception) {
            $DB->rollBack();
            Toolbox::logInFile('provconnect', sprintf("Association failed (%s at %s:%d)\n", get_class($exception), basename($exception->getFile()), $exception->getLine()));
            $row['status'] = 'Conflict';
            $row['reason'] = $exception instanceof PluginProvconnectException
                ? $exception->getMessage()
                : __('Association was not saved. Check permissions or refresh after concurrent changes.', 'provconnect');
            $row['computer'] = null;
        } finally {
            $DB->releaseLock($lock);
        }
    }

    private static function replacePreviousManager(array $row, string $source, array &$computer): bool
    {
        global $DB;
        if ($row['method'] !== 'manual' || ($row['replace_previous_manager'] ?? false) !== true) {
            return false;
        }
        $links = iterator_to_array($DB->request([
            'FROM' => self::TABLE, 'WHERE' => ['computers_id' => (int) $computer['id']],
        ]), false);
        if (count($links) !== 1 || $links[0]['source_hash'] === $source) {
            return false;
        }
        $old = $links[0];
        $legacy = strtolower(trim($computer['provconnect'] ?? ''));
        if ($legacy !== '' && $legacy !== $old['agent_identifier']) {
            throw new PluginProvconnectException(__('The stored associations disagree. Refresh and check the computer before replacing its link.', 'provconnect'));
        }
        if (!$DB->delete(self::TABLE, ['id' => (int) $old['id'], 'computers_id' => (int) $computer['id'], 'source_hash' => $old['source_hash']])) {
            throw new RuntimeException(__('Unable to replace the previous manager association.', 'provconnect'));
        }
        // Retire an imported identifier only when the new association commits.
        $computer['provconnect'] = '';
        return true;
    }

    private static function checkAssociation(array $row, string $source, array $computer): void
    {
        global $DB;
        $legacy = strtolower(trim($computer['provconnect'] ?? ''));
        if ($legacy !== '' && $legacy !== $row['guid']) {
            throw new PluginProvconnectException(__('This computer already has a different association. For a link from an older manager, select Replace association from previous manager.', 'provconnect'));
        }
        if ($row['method'] === 'criteria') {
            $computer['mac'] = [];
            foreach ($DB->request(['FROM' => 'glpi_networkports', 'WHERE' => [
                'itemtype' => 'Computer', 'items_id' => (int) $computer['id'], 'is_deleted' => 0,
            ]]) as $port) {
                $computer['mac'][] = $port['mac'];
            }
            if (!PluginProvconnectIdentification::agrees($row, $computer, $row['criteria'])) {
                throw new RuntimeException(__('Computer identification changed during synchronization.', 'provconnect'));
            }
        }
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['OR' => [
            'computers_id' => (int) $computer['id'],
            'AND' => ['source_hash' => $source, 'agent_identifier' => $row['guid']],
        ]]]) as $link) {
            if ($link['source_hash'] !== $source || $link['agent_identifier'] !== $row['guid']
                || (int) $link['computers_id'] !== (int) $computer['id']) {
                if ((int) $link['computers_id'] !== (int) $computer['id']) {
                    throw new PluginProvconnectException(__('This ProvConnect device is already linked to another GLPI computer. Its association was preserved.', 'provconnect'));
                }
                throw new PluginProvconnectException(__('This computer is linked to a different device or manager. Only links from a previous manager can be replaced with the replacement checkbox.', 'provconnect'));
            }
        }
    }
}

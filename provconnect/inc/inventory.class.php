<?php

require_once __DIR__ . '/inventorypriority.class.php';

/** Import technical inventory using GLPI objects; GLPI remains owner of business fields. */
final class PluginProvconnectInventory
{
    public static function policy(string $source): ?array
    {
        $stored = Config::getConfigurationValues('plugin:provconnect', ['inventory_entity', 'inventory_source', 'inventory_create']);
        return isset($stored['inventory_entity']) && ($stored['inventory_source'] ?? '') === $source ? $stored : null;
    }

    public static function save(bool $create): void
    {
        Session::checkRight('config', UPDATE);
        Session::checkRight('computer', UPDATE);
        if ($create) {
            Session::checkRight('computer', CREATE);
        }
        $connection = Config::getConfigurationValues('plugin:provconnect', ['server_url']);
        Config::setConfigurationValues('plugin:provconnect', ['inventory_create' => $create ? '1' : '0', 'inventory_entity' => (string) Session::getActiveEntity(),
            'inventory_source' => hash('sha256', $connection['server_url'] ?? ''), 'inventory_revision' => bin2hex(random_bytes(16))]);
    }

    public static function initialize(string $manager): void
    {
        if (self::policy(hash('sha256', $manager)) === null && Session::haveRight('computer', UPDATE)) {
            self::save(false);
        }
    }

    public static function needsAssociation(string $source, string $guid): bool
    {
        global $DB;
        require_once __DIR__ . '/devices.class.php';
        return self::policy($source) !== null && !isset(PluginProvconnectDevices::matchingExclusions($source)[strtolower($guid)])
            && count($DB->request(['SELECT' => ['id'], 'FROM' => PluginProvconnectDevices::TABLE,
                'WHERE' => ['source_hash' => $source, 'agent_identifier' => strtolower($guid)], 'LIMIT' => 1])) === 0;
    }

    public static function consume(array $device, string $source, bool $webhook = false): bool
    {
        global $DB;
        foreach (['connection', 'devices', 'matcher'] as $class) {
            require_once __DIR__ . '/' . $class . '.class.php';
        }
        PluginProvconnectConnection::validateInventory($device);
        if (strtolower($device['AgentIdentifier']) === 'ffffffff-ffff-ffff-ffff-ffffffffffff') {
            return false;
        }
        $policy = self::policy($source);
        if ($policy === null || trim($device['Hostname']) === '') {
            return false;
        }
        $entity = (int) $policy['inventory_entity'];
        $refresh = [];
        if (!$webhook) {
            Session::checkRight('computer', UPDATE);
            if ($entity !== (int) Session::getActiveEntity()) {
                throw new RuntimeException('Inventory is restricted to its configured entity.');
            }
        }
        $entityObject = new Entity();
        if (!$entityObject->getFromDB($entity)) {
            throw new RuntimeException('Inventory entity no longer exists.');
        }
        $lock = 'pcinventory:' . substr($source, 0, 20);
        if (!$DB->getLock($lock)) {
            throw new RuntimeException('Another inventory import is running.');
        }
        try {
            $link = ['source_hash' => $source, 'agent_identifier' => strtolower($device['AgentIdentifier'])];
            if (!self::needsAssociation($source, $device['AgentIdentifier'])) {
                return false;
            }
            $DB->beginTransaction();
            $candidate = self::candidate($device, $source, $entity);
            if ($candidate === false || ($candidate === null && (($policy['inventory_create'] ?? '') !== '1' || empty($device['InventoryDateUtc'])))) {
                $DB->rollBack();
                return false;
            }
            $computer = new Computer();
            if ($candidate === null) {
                if (!$webhook) {
                    Session::checkRight('computer', CREATE);
                }
                $id = (int) $computer->add(self::fields($device, $computer, $refresh) + ['entities_id' => $entity, '_auto' => 1]);
                if ($id <= 0) {
                    throw new RuntimeException('GLPI refused computer creation.');
                }
            } else {
                $id = (int) $candidate['id'];
                if (!$computer->getFromDB($id) || (!$webhook && !$computer->can($id, UPDATE))) {
                    throw new RuntimeException('Computer cannot be associated.');
                }
            }
            if (count($DB->request(['FROM' => PluginProvconnectDevices::TABLE, 'WHERE' => $link])) === 0
                && !$DB->insert(PluginProvconnectDevices::TABLE, $link + ['computers_id' => $id, 'match_method' => 'inventory'])) {
                throw new RuntimeException('Unable to associate the imported computer.');
            }
            if ($candidate === null) {
                self::operatingSystem($device, $id, $entity, $refresh);
                self::network($device, $id, $entity, $source, $refresh);
                self::components($device, $id, $entity, $source, $refresh);
            }
            $DB->commit();
            return true;
        } catch (Throwable $exception) {
            $DB->rollBack();
            throw $exception;
        } finally {
            $DB->releaseLock($lock);
        }
    }

    /** @return array|false|null A match, an ambiguous match, or no match. */
    private static function candidate(array $device, string $source, int $entity)
    {
        global $DB;
        $computers = PluginProvconnectDevices::computers($entity);
        $normalized = ['guid' => strtolower($device['AgentIdentifier']), 'hostname' => $device['Hostname'],
            'serial' => $device['Serial'], 'mac' => $device['MacAddress']];
        $links = iterator_to_array($DB->request(['FROM' => PluginProvconnectDevices::TABLE]), false);
        $plan = PluginProvconnectMatcher::plan([$normalized], $computers, $links, $source, PluginProvconnectDevices::criteria($entity))[0];
        if (in_array($plan['status'], ['Conflict', 'Ambiguous'], true)) {
            return false;
        }
        if ($plan['computer'] !== null) {
            return $plan['computer'];
        }
        // A partial match must be resolved manually rather than creating a second asset.
        foreach ($computers as $computer) {
            foreach (array_keys(PluginProvconnectIdentification::FIELDS) as $field) {
                if (array_intersect(PluginProvconnectIdentification::values($normalized, $field), PluginProvconnectIdentification::values($computer, $field)) !== []) {
                    return false;
                }
            }
        }
        return null;
    }

    private static function fields(array $device, Computer $computer, array $refresh): array
    {
        $priority = new PluginProvconnectInventoryPriority($computer, $refresh);
        $input = ['name' => trim($device['Hostname'])];
        if (PluginProvconnectIdentification::values(['serial' => $device['Serial']], 'serial') !== []) {
            $input['serial'] = trim($device['Serial']);
        }
        foreach (['Manufacturer' => ['Manufacturer', 'manufacturers_id'], 'Model' => ['ComputerModel', 'computermodels_id']] as $field => $mapping) {
            if (trim($device[$field]) !== '' && $priority->allows($mapping[1])) {
                $input[$mapping[1]] = self::dropdown($mapping[0], trim($device[$field]));
            }
        }
        return $priority->changes($input);
    }

    private static function dropdown(string $class, string $name): int
    {
        $item = new $class();
        if (self::loadFirst($item, ['name' => $name])) {
            return (int) $item->getID();
        }
        $id = (int) $item->add(['name' => $name]);
        if ($id <= 0) {
            throw new RuntimeException('GLPI refused an inventory dropdown value.');
        }
        return $id;
    }

    private static function loadFirst(CommonDBTM $item, array $criteria): bool
    {
        $rows = $item->find($criteria, ['id ASC'], 1);
        return $rows !== [] && $item->getFromDB((int) reset($rows)['id']);
    }

    private static function updateItem(CommonDBTM $item, array $input): bool
    {
        $input += ['id' => (int) $item->getID(), '_auto' => 1];
        // GLPI's lock manager recognises an explicit dynamic flag as an inventory write.
        // Preserve its current value rather than taking over a manually managed asset.
        if (array_key_exists('is_dynamic', $item->fields)) {
            $input['is_dynamic'] = $item->fields['is_dynamic'];
        }
        return $item->update($input);
    }

    private static function operatingSystem(array $device, int $computer, int $entity, array $refresh): void
    {
        if (trim($device['OperatingSystem']) === '') {
            return;
        }
        $os = new Item_OperatingSystem();
        $existing = self::loadFirst($os, ['itemtype' => 'Computer', 'items_id' => $computer]);
        $priority = new PluginProvconnectInventoryPriority($os, $refresh);
        $name = new OperatingSystem();
        $same = !$existing || empty($os->fields['operatingsystems_id'])
            || ($name->getFromDB((int) $os->fields['operatingsystems_id']) && strcasecmp(trim($name->fields['name']), trim($device['OperatingSystem'])) === 0);
        if (!$same && !$priority->allows('operatingsystems_id')) {
            return; // Do not attach the incoming version to a different, preserved operating system.
        }
        $input = [];
        $values = ['operatingsystems_id' => ['OperatingSystem', trim($device['OperatingSystem'])],
            'operatingsystemversions_id' => ['OperatingSystemVersion', trim($device['OsVersion'])],
            'operatingsystemarchitectures_id' => ['OperatingSystemArchitecture', ['_64_Bit' => '64-bit', '_32_Bit' => '32-bit'][$device['OsArchitecture']] ?? '']];
        if (!$same) {
            foreach (array_keys($values) as $field) {
                if (!empty($os->fields[$field]) && !$priority->allows($field)) {
                    return; // Keep the complete OS identity consistent when a dependent value is protected.
                }
            }
        }
        foreach ($values as $field => $mapping) {
            if ($mapping[1] !== '' && $priority->allows($field)) {
                $input[$field] = self::dropdown($mapping[0], $mapping[1]);
            }
        }
        $input = $priority->changes($input);
        if ($input === []) {
            return;
        }
        if (empty($os->fields['operatingsystems_id']) && empty($input['operatingsystems_id'])) {
            return;
        }
        $ok = $existing ? self::updateItem($os, $input)
            : $os->add(['itemtype' => 'Computer', 'items_id' => $computer, 'entities_id' => $entity, '_auto' => 1] + $input);
        if (!$ok) {
            throw new RuntimeException('GLPI refused the operating system inventory.');
        }
    }

    private static function network(array $device, int $computer, int $entity, string $source, array $refresh): void
    {
        $macs = PluginProvconnectIdentification::values(['mac' => $device['MacAddress']], 'mac');
        if ($macs === []) {
            return;
        }
        $mac = implode(':', str_split($macs[0], 2));
        $port = new NetworkPort();
        $found = self::loadFirst($port, ['itemtype' => 'Computer', 'items_id' => $computer, 'mac' => $mac, 'is_deleted' => 0]);
        // A dedicated port avoids rewriting interfaces maintained by a GLPI inventory agent.
        $input = ['itemtype' => 'Computer', 'items_id' => $computer, 'entities_id' => $entity,
            'name' => 'ProvConnect', 'instantiation_type' => 'NetworkPortEthernet', 'mac' => $mac];
        if (!$found) {
            $existing = self::loadFirst($port, ['itemtype' => 'Computer', 'items_id' => $computer, 'name' => 'ProvConnect', 'is_deleted' => 0]);
            if (!$existing && !in_array('mac', $refresh, true) && $port->find(['itemtype' => 'Computer', 'items_id' => $computer,
                'is_deleted' => 0, 'NOT' => ['mac' => '']], ['id ASC'], 1) !== []) {
                return;
            }
            $priority = new PluginProvconnectInventoryPriority($port, $refresh);
            $changes = $priority->changes(['mac' => $mac]);
            $ok = true;
            if ($existing && $changes !== []) {
                $ok = self::updateItem($port, $changes);
            } elseif (!$existing && $changes !== []) {
                $ok = $port->add(array_replace($input, $changes) + ['_auto' => 1]);
            } elseif (!$existing) {
                return;
            }
            if (!$ok) {
                throw new RuntimeException('GLPI refused the network inventory.');
            }
        }
        if (filter_var($device['IpAddress'], FILTER_VALIDATE_IP)) {
            $name = new NetworkName();
            $criteria = ['itemtype' => 'NetworkPort', 'items_id' => (int) $port->getID(), 'name' => ''];
            $input = $criteria + ['entities_id' => $entity];
            if (!self::loadFirst($name, $criteria)) {
                if (!$name->add($input)) {
                    throw new RuntimeException('GLPI refused the network address.');
                }
            }
            self::address($device['IpAddress'], (int) $name->getID(), $computer, $entity, $source, $refresh);
        }
    }

    private static function address(string $ip, int $networkName, int $computer, int $entity, string $source, array $refresh): void
    {
        global $DB;
        $criteria = ['source_hash' => $source, 'computers_id' => $computer, 'kind' => 'IPAddress', 'slot' => 0];
        $owned = iterator_to_array($DB->request(['FROM' => 'glpi_plugin_provconnect_inventoryitems', 'WHERE' => $criteria]), false);
        $address = new IPAddress();
        $input = ['itemtype' => 'NetworkName', 'items_id' => $networkName, 'name' => $ip, 'entities_id' => $entity];
        if ($owned !== [] && $address->getFromDB((int) $owned[0]['items_id'])) {
            $changes = (new PluginProvconnectInventoryPriority($address, $refresh))->changes(['name' => $ip], ['name' => 'ip']);
            if ($changes !== [] && !self::updateItem($address, $changes
                + ['items_id' => $networkName, 'itemtype' => 'NetworkName'])) {
                throw new RuntimeException('GLPI refused the IP address update.');
            }
            return;
        }
        if (self::loadFirst($address, ['itemtype' => 'NetworkName', 'items_id' => $networkName, 'is_deleted' => 0])) {
            return;
        }
        if (!(new PluginProvconnectInventoryPriority($address, $refresh))->allows('name', 'ip')) {
            return;
        }
        $id = (int) $address->add($input + ['_auto' => 1]);
        if ($id <= 0 || ($owned === []
            ? !$DB->insert('glpi_plugin_provconnect_inventoryitems', $criteria + ['items_id' => $id])
            : !$DB->update('glpi_plugin_provconnect_inventoryitems', ['items_id' => $id], $criteria))) {
            throw new RuntimeException('Unable to save the imported IP address.');
        }
    }

    private static function components(array $device, int $computer, int $entity, string $source, array $refresh): void
    {
        global $DB;
        $context = ['computer' => $computer, 'entity' => $entity, 'source' => $source, 'refresh' => $refresh];
        foreach (['Processors' => ['DeviceProcessor', 'Item_DeviceProcessor', 'deviceprocessors_id'],
            'Memories' => ['DeviceMemory', 'Item_DeviceMemory', 'devicememories_id'],
            'Disks' => ['DeviceHardDrive', 'Item_DeviceHardDrive', 'deviceharddrives_id']] as $kind => $mapping) {
            $relation = new $mapping[1]();
            $existing = $relation->find(['itemtype' => 'Computer', 'items_id' => $computer]);
            $owned = iterator_to_array($DB->request(['FROM' => 'glpi_plugin_provconnect_inventoryitems',
                'WHERE' => ['source_hash' => $source, 'computers_id' => $computer, 'kind' => $kind]]), false);
            $foreign = array_diff(array_map('intval', array_keys($existing)), array_map('intval', array_column($owned, 'items_id'))) !== [];
            foreach ($device[$kind] ?? [] as $slot => $component) {
                self::component($component, $kind, $mapping, $slot, $context, $foreign);
            }
        }
    }

    private static function component(array $component, string $kind, array $mapping, int $slot, array $context, bool $hasExisting): void
    {
        global $DB;
        $computer = $context['computer'];
        $entity = $context['entity'];
        $source = $context['source'];
        $refresh = $context['refresh'];
        $criteria = ['source_hash' => $source, 'computers_id' => $computer, 'kind' => $kind, 'slot' => $slot];
        $owned = iterator_to_array($DB->request(['FROM' => 'glpi_plugin_provconnect_inventoryitems', 'WHERE' => $criteria]), false);
        if ($owned === [] && $hasExisting) {
            return; // Preserve components maintained by another inventory source.
        }
        $relation = new $mapping[1]();
        $existing = $owned !== [] && $relation->getFromDB((int) $owned[0]['items_id'])
            && $relation->fields['itemtype'] === 'Computer' && (int) $relation->fields['items_id'] === $computer;
        if (!$existing) {
            $relation = new $mapping[1]();
        }
        $priority = new PluginProvconnectInventoryPriority($relation, $refresh);
        $prefix = ['Processors' => 'processor', 'Memories' => 'memory', 'Disks' => 'disk'][$kind];
        $aliases = [$mapping[2] => $prefix . '_model', 'serial' => $prefix . '_serial',
            'size' => 'memory_size', 'capacity' => 'disk_capacity'];
        $input = [];
        $designation = trim($component['Name']);
        if (!$existing && $designation === '') {
            $designation = 'ProvConnect ' . $kind;
        }
        if ($designation !== '' && $priority->allows($mapping[2], $aliases[$mapping[2]])) {
            $item = new $mapping[0]();
            if (!self::loadFirst($item, ['designation' => $designation])
                && !$item->add(['designation' => $designation])) {
                throw new RuntimeException('GLPI refused a component definition.');
            }
            $input[$mapping[2]] = (int) $item->getID();
        }
        if ($kind === 'Processors') {
            foreach (['frequency' => 'Frequency', 'nbcores' => 'Cores'] as $field => $property) {
                if ($component[$property] > 0) {
                    $input[$field] = (int) $component[$property];
                }
            }
        } else {
            if ($component['SizeBytes'] >= 1048576) {
                $input[$kind === 'Memories' ? 'size' : 'capacity'] = (int) floor($component['SizeBytes'] / 1048576);
            }
            if (trim($component['Serial']) !== '') {
                $input['serial'] = trim($component['Serial']);
            }
        }
        $input = $priority->changes($input, $aliases);
        if ($existing) {
            if ($input !== [] && !self::updateItem($relation, $input)) {
                throw new RuntimeException('GLPI refused a component update.');
            }
            return;
        }
        if (empty($input[$mapping[2]])) {
            return; // A missing or locked component model cannot create a valid relationship.
        }
        $id = (int) $relation->add(['itemtype' => 'Computer', 'items_id' => $computer, 'entities_id' => $entity, '_auto' => 1] + $input);
        if ($id <= 0 || ($owned === []
            ? !$DB->insert('glpi_plugin_provconnect_inventoryitems', $criteria + ['items_id' => $id])
            : !$DB->update('glpi_plugin_provconnect_inventoryitems', ['items_id' => $id], $criteria))) {
            throw new RuntimeException('Unable to save imported component ownership.');
        }
    }
}

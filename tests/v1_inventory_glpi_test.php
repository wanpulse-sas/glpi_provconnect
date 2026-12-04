<?php

if (!defined('GLPI_ROOT')) {
    require __DIR__ . '/../../../inc/includes.php';
}
Session::checkRight('config', UPDATE);
Plugin::load('provconnect');
require_once Plugin::getPhpDir('provconnect') . '/inc/incremental.class.php';
PluginProvconnectIncremental::dependencies();

global $DB, $CFG_GLPI;
$source = hash('sha256', 'https://inventory-fixture.example.test/' . bin2hex(random_bytes(5)));
$keys = ['inventory_source', 'inventory_entity', 'inventory_create'];
$backup = Config::getConfigurationValues('plugin:provconnect', $keys);
$notifications = $CFG_GLPI['use_notifications'];
$CFG_GLPI['use_notifications'] = 0;
$entity = (int) Session::getActiveEntity();
$suffix = bin2hex(random_bytes(4));
$ids = [];
$expect = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
try {
    Config::setConfigurationValues('plugin:provconnect', ['inventory_source' => $source,
        'inventory_entity' => (string) $entity, 'inventory_create' => '0']);
    $expectedName = 'ProvConnect existing ' . $suffix;
    $computer = new Computer();
    $existing = (int) $computer->add(['name' => $expectedName, 'entities_id' => $entity]);
    $expect($existing > 0, 'Unable to create the existing-asset fixture.');
    $ids[] = $existing;
    $device = ['AgentIdentifier' => '77777777-2222-4222-8222-222222222222', 'Hostname' => $expectedName,
        'Serial' => 'SERIAL-NEW', 'Manufacturer' => 'V1 fixture maker', 'Model' => 'Fixture model',
        'OperatingSystem' => 'Fixture OS', 'OsVersion' => 'Fixture version', 'OsArchitecture' => '_32_Bit',
        'MacAddress' => '02:22:33:44:55:66', 'IpAddress' => '192.0.2.101',
        'InventoryDateUtc' => '2026-01-15T12:00:00Z',
        'Processors' => [['Name' => 'Fixture CPU', 'Frequency' => 2400, 'Cores' => 4]],
        'Memories' => [['Name' => 'Fixture memory', 'Serial' => 'MEM-FIXTURE', 'SizeBytes' => 4294967296]],
        'Disks' => [['Name' => 'Fixture disk', 'Serial' => 'DISK-FIXTURE', 'SizeBytes' => 137438953472]]];
    $expect(PluginProvconnectInventory::consume($device, $source, true), 'Expected to link a matching computer.');
    $computer->getFromDB($existing);
    $expect(trim((string) $computer->fields['serial']) === '', 'Matching filled a blank existing field.');
    $expect(count($DB->request(['FROM' => Item_OperatingSystem::getTable(), 'WHERE' => ['itemtype' => Computer::class,
        'items_id' => $existing]])) === 0, 'Matching wrote OS data to an existing asset.');

    $device['AgentIdentifier'] = '77777777-3333-4333-8333-333333333333';
    $device['Hostname'] = 'ProvConnect new ' . $suffix;
    $expect(!PluginProvconnectInventory::consume($device, $source, true), 'Created a new computer with creation disabled.');
    Config::setConfigurationValues('plugin:provconnect', ['inventory_create' => '1']);
    $pending = $device;
    $pending['InventoryDateUtc'] = null;
    $expect(!PluginProvconnectInventory::consume($pending, $source, true), 'Created a computer before initial inventory was ready.');
    $expect(PluginProvconnectInventory::consume($device, $source, true), 'New computer was not imported.');
    $link = iterator_to_array($DB->request(['FROM' => PluginProvconnectDevices::TABLE, 'WHERE' => [
        'source_hash' => $source, 'agent_identifier' => $device['AgentIdentifier']]]), false)[0];
    $created = (int) $link['computers_id'];
    $ids[] = $created;
    $computer->getFromDB($created);
    $expect($computer->fields['serial'] === 'SERIAL-NEW', 'Imported computer is missing its initial serial.');
    foreach (['glpi_items_operatingsystems', 'glpi_items_deviceprocessors', 'glpi_items_devicememories', 'glpi_items_deviceharddrives', 'glpi_networkports'] as $table) {
        $expect(
            count($DB->request(['FROM' => $table, 'WHERE' => ['itemtype' => Computer::class, 'items_id' => $created]])) > 0,
            'New computer is missing initial data from ' . $table,
        );
    }
    $device['Serial'] = 'CHANGED';
    $expect(!PluginProvconnectInventory::consume($device, $source, true), 'Existing association was synchronized again.');
    $computer->getFromDB($created);
    $expect($computer->fields['serial'] === 'SERIAL-NEW', 'An existing association was overwritten.');
    echo 'V1 initial inventory and link-only matching checks passed.';
} finally {
    $DB->delete(PluginProvconnectDevices::TABLE, ['source_hash' => $source]);
    foreach ($ids as $id) {
        (new Computer())->delete(['id' => $id], true);
    }
    Config::deleteConfigurationValues('plugin:provconnect', $keys);
    Config::setConfigurationValues('plugin:provconnect', $backup);
    $CFG_GLPI['use_notifications'] = $notifications;
}

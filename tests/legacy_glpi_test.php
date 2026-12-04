<?php

// Simulate the obsolete schema only in a disposable test instance, never production.
if (!defined('GLPI_ROOT')) {
    require __DIR__ . '/../../../inc/includes.php';
}
Session::checkRight('config', UPDATE);
Plugin::load('provconnect');
require_once Plugin::getPhpDir('provconnect') . '/hook.php';
global $DB;
$entity = (int) Session::getActiveEntity();
$ids = [];
$hadColumn = $DB->fieldExists('glpi_computers', 'provconnect');
$backup = Config::getConfigurationValues('plugin:provconnect', ['legacy_identifiers_imported']);
try {
    if (!$hadColumn) {
        $migration = new Migration('fixture');
        $migration->addField('glpi_computers', 'provconnect', 'string', ['null' => true, 'value' => null]);
        $migration->executeMigration();
        $DB->fieldExists('glpi_computers', 'provconnect', false);
    }
    foreach (['Unverified legacy fixture', 'Already linked legacy fixture'] as $name) {
        $id = (int) (new Computer())->add(['name' => $name, 'entities_id' => $entity]);
        if (!$id) {
            throw new RuntimeException('Unable to create legacy fixture.');
        }
        $ids[] = $id;
        $DB->update('glpi_computers', ['provconnect' => 'aaaaaaaa-bbbb-cccc-dddd-111111111111'], ['id' => $id]);
    }
    $DB->insert('glpi_plugin_provconnect_links', ['source_hash' => hash('sha256', 'legacy-fixture'), 'agent_identifier' => 'bbbbbbbb-cccc-dddd-eeee-222222222222', 'computers_id' => $ids[1], 'match_method' => 'manual']);
    Config::deleteConfigurationValues('plugin:provconnect', ['legacy_identifiers_imported']);
    plugin_provconnect_importLegacyIdentifiers();
    $imported = iterator_to_array($DB->request(['FROM' => 'glpi_plugin_provconnect_legacyidentifiers', 'WHERE' => ['computers_id' => $ids]]), false);
    if (count($imported) !== 1 || (int) $imported[0]['computers_id'] !== $ids[0] || $imported[0]['agent_identifier'] !== 'aaaaaaaa-bbbb-cccc-dddd-111111111111') {
        throw new RuntimeException('Import must preserve unverified identifiers and leave authoritative associations alone.');
    }
    foreach ($DB->request(['FROM' => 'glpi_computers', 'WHERE' => ['id' => $ids]]) as $computer) {
        if ($computer['provconnect'] !== 'aaaaaaaa-bbbb-cccc-dddd-111111111111') {
            throw new RuntimeException('Migration changed core data.');
        }
    }
    $DB->delete('glpi_plugin_provconnect_legacyidentifiers', ['computers_id' => $ids[0]]);
    plugin_provconnect_importLegacyIdentifiers();
    if (count($DB->request(['FROM' => 'glpi_plugin_provconnect_legacyidentifiers', 'WHERE' => ['computers_id' => $ids[0]]])) !== 0) {
        throw new RuntimeException('Reinstallation must not reimport a retired legacy identifier.');
    }
    echo 'Legacy migration preserves identifiers, existing links and core data; import is idempotent.';
} finally {
    if ($ids !== []) {
        $DB->delete('glpi_plugin_provconnect_legacyidentifiers', ['computers_id' => $ids]);
        $DB->delete('glpi_plugin_provconnect_links', ['computers_id' => $ids]);
    }
    foreach ($ids as $id) {
        (new Computer())->delete(['id' => $id], true);
    }
    if (!$hadColumn) {
        $migration = new Migration('fixture');
        $migration->dropField('glpi_computers', 'provconnect');
        $migration->executeMigration();
    }
    Config::deleteConfigurationValues('plugin:provconnect', ['legacy_identifiers_imported']);
    if ($backup !== []) {
        Config::setConfigurationValues('plugin:provconnect', $backup);
    }
}

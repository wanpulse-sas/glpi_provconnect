<?php

require_once __DIR__ . '/inc/association.class.php';
require_once __DIR__ . '/inc/monitoring.class.php';
require_once __DIR__ . '/inc/incremental.class.php';

function plugin_provconnect_install()
{
    global $DB;

    if (!$DB->tableExists('glpi_plugin_provconnect_links')) {
        $DB->doQuery('CREATE TABLE glpi_plugin_provconnect_links (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_hash CHAR(64) NOT NULL,
            agent_identifier CHAR(36) NOT NULL,
            computers_id INT UNSIGNED NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY source_agent (source_hash, agent_identifier),
            UNIQUE KEY computer (computers_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }
    if (!$DB->fieldExists('glpi_plugin_provconnect_links', 'match_method')) {
        $migration = new Migration('0.0.6');
        $migration->addField('glpi_plugin_provconnect_links', 'match_method', 'string', ['value' => 'existing']);
        $migration->executeMigration();
    }
    plugin_provconnect_importLegacyIdentifiers();
    plugin_provconnect_addAssociationColumn();
    plugin_provconnect_installMonitoring();
    plugin_provconnect_installIncremental();
    plugin_provconnect_installWebhook();
    plugin_provconnect_removeLegacyActions();
    plugin_provconnect_retireLegacyDeployment();
    return true;
}

function plugin_provconnect_installWebhook()
{
    global $DB;
    if (!$DB->tableExists('glpi_plugin_provconnect_inventoryitems')) {
        $DB->doQuery('CREATE TABLE glpi_plugin_provconnect_inventoryitems (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_hash CHAR(64) NOT NULL,
            computers_id INT UNSIGNED NOT NULL,
            kind VARCHAR(32) NOT NULL,
            slot INT UNSIGNED NOT NULL,
            items_id INT UNSIGNED NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY component (source_hash, computers_id, kind, slot)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }
    if (!$DB->tableExists('glpi_plugin_provconnect_webhook')) {
        $DB->doQuery('CREATE TABLE glpi_plugin_provconnect_webhook (
            id INT UNSIGNED NOT NULL,
            pending_token CHAR(32) NOT NULL DEFAULT \'\',
            handled_token CHAR(32) NOT NULL DEFAULT \'\',
            last_cursor VARCHAR(100) NULL,
            last_received TIMESTAMP NULL DEFAULT NULL,
            last_sync TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $DB->insert('glpi_plugin_provconnect_webhook', ['id' => 1]);
    }
}

function plugin_provconnect_installIncremental()
{
    global $DB;
    if (!$DB->tableExists(PluginProvconnectIncremental::INBOX)) {
        $DB->doQuery('CREATE TABLE glpi_plugin_provconnect_inbox (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_hash CHAR(64) NOT NULL,
            entity_scope INT NOT NULL DEFAULT -1,
            event_key VARCHAR(160) NOT NULL,
            payload MEDIUMTEXT NOT NULL,
            incident_id INT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at TIMESTAMP NULL DEFAULT NULL,
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            next_attempt TIMESTAMP NULL DEFAULT NULL,
            last_error VARCHAR(255) NULL,
            PRIMARY KEY (id), UNIQUE KEY delivery (source_hash, entity_scope, event_key),
            KEY pending (source_hash, entity_scope, completed_at, next_attempt),
            KEY incident_order (source_hash, entity_scope, incident_id, completed_at, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }
    if (!$DB->fieldExists(PluginProvconnectIncremental::INBOX, 'priority')) {
        $migration = new Migration('0.0.10');
        $migration->addField(PluginProvconnectIncremental::INBOX, 'priority', 'integer', ['value' => 1]);
        $migration->executeMigration();
    }
}

function plugin_provconnect_uninstall()
{
    global $DB;

    require_once __DIR__ . '/inc/webhook.class.php';
    $webhook = PluginProvconnectWebhook::settings();
    if (($webhook['webhook_enabled'] ?? '0') === '1') {
        try {
            require_once __DIR__ . '/inc/connection.class.php';
            require_once __DIR__ . '/inc/config.class.php';
            PluginProvconnectWebhook::disconnect();
        } catch (Throwable $exception) {
            Toolbox::logInFile('provconnect', sprintf("Remote webhook removal failed during uninstall (%s)\n", get_class($exception)));
        }
    }

    plugin_provconnect_removeLegacyActions();
    $DB->doQuery('DROP TABLE IF EXISTS glpi_plugin_provconnect_inbox');
    $DB->doQuery('DROP TABLE IF EXISTS glpi_plugin_provconnect_webhook');
    $DB->doQuery('DROP TABLE IF EXISTS glpi_plugin_provconnect_inventoryitems');
    $DB->doQuery('DROP TABLE IF EXISTS glpi_plugin_provconnect_matchingpolicies');
    $DB->doQuery('DROP TABLE IF EXISTS glpi_plugin_provconnect_events');
    $DB->doQuery('DROP TABLE IF EXISTS glpi_plugin_provconnect_policies');
    $DB->delete('glpi_displaypreferences', ['itemtype' => 'Computer', 'num' => PluginProvconnectAssociation::SEARCH_OPTION_ID]);
    Config::deleteConfigurationValues('plugin:provconnect', array_keys(Config::getConfigurationValues('plugin:provconnect')));
    $DB->doQuery('DROP TABLE IF EXISTS glpi_plugin_provconnect_links');
    $DB->doQuery('DROP TABLE IF EXISTS glpi_plugin_provconnect_legacyidentifiers');
    return true;
}

function plugin_provconnect_removeLegacyActions()
{
    (new CronTask())->deleteByCriteria(['itemtype' => [
        'PluginProvconnectMonitoring', 'PluginProvconnectMatching', 'PluginProvconnectDeviceData', 'PluginProvconnectIncremental',
    ]]);
}

function plugin_provconnect_retireLegacyDeployment()
{
    global $DB;
    $keys = ['automatic_deployment'];
    $configured = Config::getConfigurationValues('plugin:provconnect', $keys);
    $jobs = json_decode($configured['automatic_deployment'] ?? '[]', true)['jobs'] ?? [];
    if ($jobs === [] || !Plugin::isPluginActive('glpiinventory')) {
        return;
    }
    Plugin::load('glpiinventory');
    $DB->beginTransaction();
    try {
        $job = new PluginGlpiinventoryTaskjob();
        $state = new PluginGlpiinventoryTaskjobstate();
        foreach ($jobs as $binding) {
            $id = (int) ($binding['id'] ?? 0);
            if ($id <= 0 || !$job->getFromDB($id) || $job->fields['method'] !== 'deployinstall'
                || importArrayFromDB($job->fields['targets']) !== [[PluginGlpiinventoryDeployPackage::class => (int) $binding['package']]]) {
                continue;
            }
            if (importArrayFromDB($job->fields['actors']) !== [] && !$job->update(['id' => $id, 'actors' => exportArrayToDB([])])) {
                throw new RuntimeException('Unable to retire a legacy ProvConnect deployment job.');
            }
            foreach ($state->find(['plugin_glpiinventory_taskjobs_id' => $id, 'state' => PluginGlpiinventoryTaskjobstate::PREPARED]) as $row) {
                if ($state->getFromDB((int) $row['id']) && (int) $state->fields['state'] === PluginGlpiinventoryTaskjobstate::PREPARED) {
                    $state->cancel('ProvConnect installation automation retired');
                }
            }
        }
        Config::deleteConfigurationValues('plugin:provconnect', $keys);
        $DB->commit();
    } catch (Throwable $exception) {
        $DB->rollBack();
        throw $exception;
    }
}

function plugin_provconnect_importLegacyIdentifiers()
{
    global $DB;
    $table = 'glpi_plugin_provconnect_legacyidentifiers';
    if (!$DB->tableExists($table)) {
        $DB->doQuery('CREATE TABLE glpi_plugin_provconnect_legacyidentifiers (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            computers_id INT UNSIGNED NOT NULL,
            agent_identifier VARCHAR(255) NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY computer (computers_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }
    $config = Config::getConfigurationValues('plugin:provconnect', ['legacy_identifiers_imported']);
    if (!empty($config['legacy_identifiers_imported'])) {
        return;
    }
    if ($DB->fieldExists('glpi_computers', 'provconnect')) {
        $mapped = [];
        foreach ($DB->request(['SELECT' => ['computers_id'], 'FROM' => PluginProvconnectAssociation::TABLE]) as $link) {
            $mapped[(int) $link['computers_id']] = true;
        }
        foreach ($DB->request(['SELECT' => ['id', 'provconnect'], 'FROM' => 'glpi_computers']) as $computer) {
            $id = (int) $computer['id'];
            if (isset($mapped[$id]) || trim($computer['provconnect'] ?? '') === '') {
                continue;
            }
            $criteria = ['computers_id' => $id];
            if (count($DB->request(['FROM' => $table, 'WHERE' => $criteria])) === 0
                && !$DB->insert($table, $criteria + ['agent_identifier' => $computer['provconnect']])) {
                throw new RuntimeException(__('Unable to import the legacy device identifier.', 'provconnect'));
            }
        }
    }
    Config::setConfigurationValues('plugin:provconnect', ['legacy_identifiers_imported' => '1']);
    // A column left by an old release is intentionally never modified or dropped.
}

function plugin_provconnect_getAddSearchOptionsNew($itemtype)
{
    if ($itemtype !== 'Computer') {
        return [];
    }
    return [[
        'id' => PluginProvconnectAssociation::SEARCH_OPTION_ID,
        'table' => PluginProvconnectAssociation::TABLE,
        'field' => 'agent_identifier',
        'name' => __('ProvConnect association', 'provconnect'),
        'datatype' => 'string',
        'additionalfields' => ['source_hash'],
        'joinparams' => ['jointype' => 'child', 'linkfield' => 'computers_id'],
        'massiveaction' => false,
    ]];
}

function plugin_provconnect_purgeComputer(Computer $computer)
{
    global $DB;
    foreach (['glpi_plugin_provconnect_links', 'glpi_plugin_provconnect_legacyidentifiers', 'glpi_plugin_provconnect_inventoryitems'] as $table) {
        if ($DB->tableExists($table)) {
            $DB->delete($table, ['computers_id' => (int) $computer->getID()]);
        }
    }
}

function plugin_provconnect_giveItem($itemtype, $id, $data, $column)
{
    if ($itemtype !== 'Computer' || (int) $id !== PluginProvconnectAssociation::SEARCH_OPTION_ID) {
        return '';
    }
    $value = $data[$column][0] ?? [];
    $link = empty($value['name']) ? null : [
        'agent_identifier' => $value['name'], 'source_hash' => $value['source_hash'] ?? '',
    ];
    $html = in_array(Search::$output_type, [Search::HTML_OUTPUT, Search::GLOBAL_SEARCH], true);
    return PluginProvconnectAssociation::render($link, PluginProvconnectAssociation::settings(), $html);
}

function plugin_provconnect_addAssociationColumn($userId = 0)
{
    global $DB;
    $criteria = ['itemtype' => 'Computer', 'num' => PluginProvconnectAssociation::SEARCH_OPTION_ID, 'users_id' => $userId];
    if ($DB->fieldExists('glpi_displaypreferences', 'interface')) {
        $criteria['interface'] = 'central';
    }
    foreach ($DB->request(['FROM' => 'glpi_displaypreferences', 'WHERE' => $criteria]) as $row) {
        return;
    }
    // Append to the default list without replacing personal column configurations.
    $preference = new DisplayPreference();
    $preference->add($criteria);
}

function plugin_provconnect_installMonitoring()
{
    global $DB;
    if (!$DB->tableExists(PluginProvconnectMonitoring::POLICIES)) {
        $DB->doQuery('CREATE TABLE glpi_plugin_provconnect_policies (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_hash CHAR(64) NOT NULL,
            rule_guid CHAR(36) NOT NULL,
            rule_name VARCHAR(255) NOT NULL,
            entities_id INT UNSIGNED NOT NULL,
            enabled TINYINT NOT NULL DEFAULT 0,
            enabled_since INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id), UNIQUE KEY source_rule_entity (source_hash, rule_guid, entities_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }
    if (!$DB->fieldExists(PluginProvconnectMonitoring::POLICIES, 'enabled_since')) {
        $migration = new Migration('0.0.5');
        $migration->addField(PluginProvconnectMonitoring::POLICIES, 'enabled_since', 'integer', ['value' => 0]);
        $migration->executeMigration();
    }
    if (!$DB->tableExists(PluginProvconnectMonitoring::EVENTS)) {
        $DB->doQuery('CREATE TABLE glpi_plugin_provconnect_events (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_hash CHAR(64) NOT NULL,
            incident_id INT UNSIGNED NOT NULL,
            tickets_id INT UNSIGNED NOT NULL,
            rule_guid CHAR(36) NOT NULL,
            agent_identifier CHAR(36) NOT NULL,
            entities_id INT UNSIGNED NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY source_incident (source_hash, incident_id), UNIQUE KEY ticket (tickets_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

}

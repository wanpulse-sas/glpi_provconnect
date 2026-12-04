<?php

/** One durable, checkpointed consumer for incident transitions and newly matched devices. */
final class PluginProvconnectIncremental
{
    public const INBOX = 'glpi_plugin_provconnect_inbox';

    public static function dependencies(): void
    {
        foreach (['connection', 'config', 'association', 'monitoring', 'inventory'] as $class) {
            require_once __DIR__ . '/' . $class . '.class.php';
        }
    }

    private static function unresolved(string $source, ?int $entity, ?int $after = null): array
    {
        global $DB;
        $table = PluginProvconnectMonitoring::EVENTS;
        $where = [$table . '.source_hash' => $source, 'glpi_tickets.is_deleted' => 0,
            'NOT' => ['glpi_tickets.status' => [Ticket::SOLVED, Ticket::CLOSED]]];
        if ($entity !== null) {
            $where[$table . '.entities_id'] = $entity;
        }
        if ($after !== null) {
            $where[$table . '.incident_id'] = ['>', $after];
        }
        $query = ['SELECT' => $after === null ? [$table . '.rule_guid'] : [$table . '.incident_id'],
            'DISTINCT' => true, 'FROM' => $table,
            'INNER JOIN' => ['glpi_tickets' => ['ON' => [$table => 'tickets_id', 'glpi_tickets' => 'id']]],
            'WHERE' => $where];
        if ($after !== null) {
            $query['ORDER'] = [$table . '.incident_id ASC'];
            $query['LIMIT'] = 1000;
        }
        return iterator_to_array($DB->request($query), false);
    }

    private static function scope(array $settings, ?int $entity): array
    {
        global $DB;
        $source = hash('sha256', $settings['server_url']);
        $where = ['source_hash' => $source, 'enabled' => 1];
        if ($entity !== null) {
            $where['entities_id'] = $entity;
        }
        $policies = iterator_to_array($DB->request(['FROM' => PluginProvconnectMonitoring::POLICIES,
            'WHERE' => $where, 'ORDER' => ['entities_id ASC', 'rule_guid ASC']]), false);
        $rules = array_column($policies, 'rule_guid');
        foreach (self::unresolved($source, $entity) as $row) {
            $rules[] = $row['rule_guid'];
        }
        $rules = array_values(array_unique($rules));
        sort($rules);
        if (count($rules) > 512) {
            throw new PluginProvconnectException(__('The incremental rule scope exceeds the supported limit.', 'provconnect'));
        }
        $revision = Config::getConfigurationValues('plugin:provconnect', ['association_revision', 'inventory_revision']);
        $hash = hash('sha256', json_encode(['shared-glpi-actions', $settings['username'], hash('sha256', $settings['api_key']),
            $policies, $revision['association_revision'] ?? '', $revision['inventory_revision'] ?? ''], JSON_THROW_ON_ERROR));
        return [$source, $rules, $hash];
    }

    private static function stateKey(string $source, ?int $entity): string
    {
        return 'feed_' . $source . '_' . ($entity === null ? 'all' : (string) $entity);
    }

    private static function persist(string $source, ?int $entity, string $hash, array $events, string $key, array $state): void
    {
        global $DB;
        $DB->beginTransaction();
        try {
            $epoch = explode(':', $state['cursor'] ?? '')[0];
            foreach ($events as $event) {
                $criteria = ['source_hash' => $source, 'entity_scope' => $entity ?? -1,
                    'event_key' => $epoch . ':' . $event['EventId'] . ':' . hash('sha256', $hash . ($state['access_scope'] ?? ''))];
                if (count($DB->request(['FROM' => self::INBOX, 'WHERE' => $criteria])) === 0
                    && !$DB->insert(self::INBOX, $criteria + ['payload' => json_encode($event, JSON_THROW_ON_ERROR),
                        'created_at' => date('Y-m-d H:i:s'), 'attempts' => 0, 'incident_id' => $event['Incident']['Id'] ?? null,
                        'priority' => $event['Type'] === 'DeviceInventoryChanged' ? 0 : 1])) {
                    throw new RuntimeException('Unable to persist an incremental event.');
                }
            }
            Config::setConfigurationValues('plugin:provconnect', [$key => json_encode($state, JSON_THROW_ON_ERROR)]);
            $DB->commit();
        } catch (Throwable $exception) {
            $DB->rollBack();
            throw $exception;
        }
    }

    private static function fetch(
        array $settings,
        string $source,
        array $rules,
        string $hash,
        ?int $entity,
        string $key,
        array &$state,
        float $deadline
    ): void {
        for ($page = 0; $page < 20 && microtime(true) < $deadline - 1; $page++) {
            $timeout = min(10, (int) floor($deadline - microtime(true)));
            if (($state['inventory_after'] ?? null) !== null) {
                $inventory = PluginProvconnectConnection::inventoryPage($settings, $state['inventory_after']);
                $events = array_map(static function (array $device): array {
                    return ['Type' => 'DeviceInventoryChanged', 'EventId' => 'inventory:' . $device['Id'],
                        'AgentIdentifier' => $device['AgentIdentifier']];
                }, $inventory['Items']);
                $state['inventory_after'] = $inventory['HasMore'] ? $inventory['After'] : null;
                self::persist($source, $entity, $hash, $events, $key, $state);
                continue;
            }
            $bootstrap = $state['bootstrap_after'] ?? null;
            $tracked = $bootstrap === null ? [] : array_map('intval', array_column(self::unresolved($source, $entity, $bootstrap), 'incident_id'));
            $response = PluginProvconnectConnection::changes($settings, ['Cursor' => $state['cursor'] ?? null,
                'RuleGuids' => $rules, 'TrackedIncidentIds' => $tracked, 'BootstrapAfter' => $bootstrap, 'IncludeSharedMonitoring' => true,
                'IncludeInventory' => $entity === null && PluginProvconnectInventory::policy($source) !== null], $timeout);
            if (isset($state['access_scope']) && $state['access_scope'] !== $response['AccessScope']) {
                global $DB;
                $DB->beginTransaction();
                try {
                    $DB->update(
                        self::INBOX,
                        ['completed_at' => date('Y-m-d H:i:s'), 'last_error' => 'Manager grants changed; catch-up required'],
                        ['source_hash' => $source, 'entity_scope' => $entity ?? -1, 'completed_at' => null],
                    );
                    $state = ['cursor' => null, 'bootstrap_after' => null, 'scope' => $hash, 'access_scope' => $response['AccessScope']];
                    Config::setConfigurationValues('plugin:provconnect', [$key => json_encode($state, JSON_THROW_ON_ERROR)]);
                    $DB->commit();
                } catch (Throwable $exception) {
                    $DB->rollBack();
                    throw $exception;
                }
                continue;
            }
            $next = $state;
            $next['access_scope'] = $response['AccessScope'];
            $next['legacy_glpi_enabled'] = $response['LegacyGlpiEnabled'] ?? false;
            $next['cursor'] = $response['Cursor'];
            $next['has_more'] = $response['Reset'] || $response['HasMore'] || ($bootstrap !== null && !$response['BootstrapComplete']);
            if ($response['Reset']) {
                $next['bootstrap_after'] = 0;
                $next['inventory_after'] = $entity === null && PluginProvconnectInventory::policy($source) !== null ? 0 : null;
            } elseif ($bootstrap !== null) {
                $next['bootstrap_after'] = $response['BootstrapComplete'] ? null : $response['BootstrapAfter'];
            }
            self::persist($source, $entity, $hash, $response['Items'], $key, $next);
            $state = $next;
            if (!$response['Reset'] && $bootstrap === null && !$response['HasMore']) {
                break;
            }
        }
    }

    private static function deliver(array $settings, string $source, ?int $entity, float $deadline, bool $webhook, bool $legacyEnabled): array
    {
        global $DB;
        $totals = ['created' => 0, 'solved' => 0, 'skipped' => 0, 'snapshots' => 0];
        $jobs = $DB->request(['FROM' => self::INBOX, 'WHERE' => ['source_hash' => $source,
            'entity_scope' => $entity ?? -1, 'completed_at' => null,
            'OR' => ['next_attempt' => null, ['next_attempt' => ['<=', date('Y-m-d H:i:s')]]]],
            'ORDER' => ['priority ASC', 'id ASC'], 'LIMIT' => 200]);
        foreach ($jobs as $job) {
            if (microtime(true) >= $deadline - 1) {
                break;
            }
            try {
                $event = json_decode($job['payload'], true, 24, JSON_THROW_ON_ERROR);
                if ($event['Type'] === 'DeviceInventoryChanged') {
                    if ($entity === null && PluginProvconnectInventory::needsAssociation($source, $event['AgentIdentifier'])) {
                        $inventory = PluginProvconnectConnection::inventory($settings, $event['AgentIdentifier']);
                        if ($inventory !== null && PluginProvconnectInventory::consume($inventory, $source, $webhook)) {
                            $totals['snapshots']++;
                        }
                    }
                } elseif (in_array($event['Type'], ['IncidentOpened', 'IncidentClosed', 'IncidentState'], true)) {
                    if (self::earlierIncidentPending($job, $event)) {
                        continue;
                    }
                    $outcome = PluginProvconnectMonitoring::consume($event['Incident'], $event['Rule'], $source, $entity, $webhook, $legacyEnabled);
                    if ($outcome === 'failed') {
                        throw new RuntimeException('Ticket processing failed; delivery retained for retry.');
                    }
                    if ($outcome === 'created_solved') {
                        $totals['created']++;
                        $totals['solved']++;
                    } elseif (isset($totals[$outcome])) {
                        $totals[$outcome]++;
                    }
                }
                if (!$DB->update(self::INBOX, ['completed_at' => date('Y-m-d H:i:s'), 'last_error' => null], ['id' => (int) $job['id']])) {
                    throw new RuntimeException('Unable to acknowledge the local event.');
                }
            } catch (Throwable $exception) {
                $attempts = (int) $job['attempts'] + 1;
                $DB->update(self::INBOX, ['attempts' => $attempts, 'next_attempt' => date('Y-m-d H:i:s', time() + min(3600, 60 * (2 ** min($attempts - 1, 6)))),
                    'last_error' => get_class($exception)], ['id' => (int) $job['id']]);
                $totals['skipped']++;
                Toolbox::logInFile('provconnect', sprintf("Incremental delivery %d retained for retry (%s)\n", $job['id'], get_class($exception)));
            }
        }
        return $totals;
    }

    private static function earlierIncidentPending(array $job, array $event): bool
    {
        global $DB;
        // Keep transitions for this incident ordered without scanning unrelated queued events.
        return count($DB->request(['SELECT' => ['id'], 'FROM' => self::INBOX, 'WHERE' => ['source_hash' => $job['source_hash'],
            'entity_scope' => (int) $job['entity_scope'], 'completed_at' => null, 'id' => ['<', (int) $job['id']],
            'incident_id' => (int) $event['Incident']['Id']], 'LIMIT' => 1])) !== 0;
    }

    private static function cleanup(): void
    {
        global $DB;
        $ids = [];
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => self::INBOX, 'WHERE' => ['completed_at' => ['<', date('Y-m-d H:i:s', time() - 604800)]], 'LIMIT' => 1000]) as $row) {
            $ids[] = (int) $row['id'];
        }
        if ($ids !== []) {
            $DB->delete(self::INBOX, ['id' => $ids]);
        }
    }

    public static function run(?int $entity = null, ?array $settings = null, bool $webhook = false): array
    {
        global $DB;
        self::dependencies();
        $totals = ['created' => 0, 'solved' => 0, 'skipped' => 0, 'snapshots' => 0];
        if ($settings === null) {
            $stored = Config::getConfigurationValues('plugin:provconnect', ['server_url', 'api_key']);
            if (empty($stored['server_url']) || empty($stored['api_key'])) {
                return $totals;
            }
            $settings = PluginProvconnectConfig::credentials();
        }
        $settings = PluginProvconnectConnection::validate($settings);
        [$source, $rules, $hash] = self::scope($settings, $entity);
        $lock = 'pcfeed:' . substr($source, 0, 20);
        if (!$DB->getLock($lock)) {
            throw new PluginProvconnectException(__('Another incremental synchronization is already running.', 'provconnect'));
        }
        try {
            $key = self::stateKey($source, $entity);
            $stored = Config::getConfigurationValues('plugin:provconnect', [$key]);
            $state = json_decode($stored[$key] ?? 'null', true);
            if (!is_array($state) || ($state['scope'] ?? '') !== $hash) {
                // Reconcile under the new credentials/policies instead of executing old queued permissions.
                if (is_array($state) && isset($state['scope']) && $state['scope'] !== $hash) {
                    $DB->update(
                        self::INBOX,
                        ['completed_at' => date('Y-m-d H:i:s'), 'last_error' => 'Scope changed; catch-up required'],
                        ['source_hash' => $source, 'entity_scope' => $entity ?? -1, 'completed_at' => null],
                    );
                }
                $state = ['cursor' => null, 'bootstrap_after' => null, 'scope' => $hash];
            }
            $deadline = microtime(true) + 45;
            try {
                self::fetch($settings, $source, $rules, $hash, $entity, $key, $state, $deadline - 10);
            } catch (Throwable $exception) {
                Toolbox::logInFile('provconnect', sprintf("Incremental retrieval failed (%s at %s:%d)\n", get_class($exception), basename($exception->getFile()), $exception->getLine()));
                $totals['skipped']++;
                return $totals + ['pending' => true];
            }
            $delivered = self::deliver($settings, $source, $entity, $deadline, $webhook, $state['legacy_glpi_enabled'] ?? false);
            foreach ($totals as $key => $count) {
                $totals[$key] = $count + $delivered[$key];
            }
            self::cleanup();
            $pending = !empty($state['has_more']) || ($state['bootstrap_after'] ?? null) !== null
                || ($state['inventory_after'] ?? null) !== null
                || count($DB->request(['SELECT' => ['id'], 'FROM' => self::INBOX,
                    'WHERE' => ['source_hash' => $source, 'entity_scope' => $entity ?? -1, 'completed_at' => null],
                    'LIMIT' => 1])) !== 0;
            return $totals + ['pending' => $pending];
        } finally {
            $DB->releaseLock($lock);
        }
    }

}

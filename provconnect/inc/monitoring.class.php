<?php

use Glpi\Application\View\TemplateRenderer;

final class PluginProvconnectMonitoring
{
    public const POLICIES = 'glpi_plugin_provconnect_policies';
    public const EVENTS = 'glpi_plugin_provconnect_events';

    public static function dependencies(): void
    {
        require_once __DIR__ . '/connection.class.php';
        require_once __DIR__ . '/config.class.php';
    }

    public static function rules(): array
    {
        self::dependencies();
        return PluginProvconnectConnection::monitoringRules(PluginProvconnectConfig::credentials());
    }

    public static function source(): string
    {
        $settings = Config::getConfigurationValues('plugin:provconnect', ['server_url']);
        return hash('sha256', $settings['server_url'] ?? '');
    }

    public static function policies(int $entity): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::POLICIES,
            'WHERE' => ['source_hash' => self::source(), 'entities_id' => $entity]]), false);
    }

    public static function save(array $input): void
    {
        $guid = $input['rule_guid'] ?? null;
        if (!is_string($guid) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $guid)) {
            throw new InvalidArgumentException(__('Invalid rule selection.', 'provconnect'));
        }
        $actions = ['RuleGuid' => $guid];
        foreach (['Open' => 'open', 'Close' => 'close', 'PreviousOpen' => 'previous_open', 'PreviousClose' => 'previous_close'] as $name => $field) {
            $value = $input[$field] ?? '0';
            if (!in_array($value, ['0', '1'], true)) {
                throw new InvalidArgumentException(__('Invalid rule selection.', 'provconnect'));
            }
            $actions[$name] = $value === '1';
        }
        PluginProvconnectConnection::updateMonitoringRule(PluginProvconnectConfig::credentials(), $actions);
    }

    public static function usesSharedActions(array $rule): bool
    {
        // The extra field distinguishes explicit settings from the earlier plugin-only selections.
        return array_key_exists('GlpiActionsConfigured', $rule)
            && ($rule['GlpiActionsConfigured'] || $rule['GlpiOnOpening'] || $rule['GlpiOnClosing']);
    }

    public static function run(?int $entity = null): array
    {
        require_once __DIR__ . '/incremental.class.php';
        return PluginProvconnectIncremental::run($entity);
    }

    public static function consume(array $incident, array $rule, string $source, ?int $entity, bool $webhook = false, bool $legacyEnabled = false): string
    {
        return self::process($incident, $rule, $source, $entity, $webhook, $legacyEnabled);
    }

    private static function process(array $incident, array $rule, string $source, ?int $entity, bool $webhook, bool $legacyEnabled): string
    {
        global $DB;
        $criteria = ['source_hash' => $source, 'incident_id' => $incident['Id']];
        $event = iterator_to_array($DB->request(['FROM' => self::EVENTS, 'WHERE' => $criteria]), false);
        $DB->beginTransaction();
        try {
            $shared = self::usesSharedActions($rule);
            if ($event === []) {
                $outcome = $legacyEnabled ? 'skipped' : self::create($incident, $rule, $source, $entity, $webhook);
            } else {
                $outcome = !$shared || $rule['GlpiOnClosing'] ? self::recover($incident, $event[0], $entity, $webhook) : '';
            }
            if ($outcome === 'created' && $incident['Status'] === 'Closed') {
                $created = iterator_to_array($DB->request(['FROM' => self::EVENTS, 'WHERE' => $criteria]), false);
                if (self::recover($incident, $created[0], $entity, $webhook) === 'skipped') {
                    throw new RuntimeException(__('Recovery could not be applied to the new ticket.', 'provconnect'));
                }
                $outcome = 'created_solved';
            }
            $DB->commit();
            return $outcome;
        } catch (Throwable $exception) {
            $DB->rollBack();
            Toolbox::logInFile('provconnect', sprintf("Monitoring incident %d failed (%s at %s:%d)\n", $incident['Id'], get_class($exception), basename($exception->getFile()), $exception->getLine()));
            return 'failed';
        }
    }

    private static function create(array $incident, array $rule, string $source, ?int $entity, bool $webhook): string
    {
        global $DB;
        $guid = strtolower($incident['RuleGuid']);
        $shared = self::usesSharedActions($rule);
        if (!in_array($incident['Status'], ['Open', 'Closed'], true)) {
            return '';
        }
        if ($incident['GlpiTicketId'] !== 0 || !$rule['Enabled']
            || ($shared ? !$rule['GlpiOnOpening'] || $incident['Status'] !== 'Open' : $rule['GlpiOnOpening'] || $rule['GlpiOnClosing'])) {
            return 'skipped';
        }
        $links = iterator_to_array($DB->request(['FROM' => 'glpi_plugin_provconnect_links', 'WHERE' => [
            'source_hash' => $source, 'agent_identifier' => strtolower($incident['AgentIdentifier']),
        ]]), false);
        if (count($links) !== 1) {
            return 'skipped';
        }
        $computer = new Computer();
        if (!$computer->getFromDB((int) $links[0]['computers_id']) || $computer->fields['is_deleted'] || $computer->fields['is_template']) {
            return 'skipped';
        }
        if (!$webhook && !$computer->can($computer->getID(), READ)) {
            return 'skipped';
        }
        $computerEntity = (int) $computer->fields['entities_id'];
        if ($entity !== null && $computerEntity !== $entity) {
            return '';
        }
        if (!self::allowsNewTicket($incident, $source, $guid, $computerEntity, $shared)) {
            return '';
        }
        $ticket = new Ticket();
        $name = mb_substr(sprintf(__('[ProvConnect] %1$s - %2$s', 'provconnect'), $incident['RuleName'], $incident['Hostname']), 0, 255);
        $content = TemplateRenderer::getInstance()->render('@provconnect/incident.html.twig', ['incident' => $incident]);
        $urgency = ['High' => 5, 'Normal' => 3, 'Low' => 2][$incident['AlertLevel'] ?? 'Normal'] ?? 3;
        $id = $ticket->add(['name' => $name, 'content' => $content, 'entities_id' => $computerEntity,
            'type' => Ticket::INCIDENT_TYPE, 'status' => Ticket::INCOMING, 'urgency' => $urgency, 'impact' => 3]);
        if (!$id || !(new Item_Ticket())->add(['tickets_id' => $id, 'itemtype' => 'Computer', 'items_id' => $computer->getID()])) {
            throw new RuntimeException(__('Ticket creation failed.', 'provconnect'));
        }
        if (!$DB->insert(self::EVENTS, ['source_hash' => $source, 'incident_id' => $incident['Id'], 'tickets_id' => $id,
            'rule_guid' => $guid, 'agent_identifier' => strtolower($incident['AgentIdentifier']), 'entities_id' => $computerEntity])) {
            throw new RuntimeException(__('Incident mapping failed.', 'provconnect'));
        }
        return 'created';
    }

    private static function allowsNewTicket(array $incident, string $source, string $guid, int $entity, bool $shared): bool
    {
        global $DB;
        $policies = iterator_to_array($DB->request(['FROM' => self::POLICIES,
            'WHERE' => ['source_hash' => $source, 'rule_guid' => $guid]]), false);
        if ($policies === []) {
            return $shared;
        }
        foreach ($policies as $policy) {
            if ((int) $policy['entities_id'] === $entity && $policy['enabled']) {
                return $incident['Status'] !== 'Closed' || ((int) $policy['enabled_since'] > 0
                    && strtotime($incident['StartDate'] ?? '') >= (int) $policy['enabled_since']);
            }
        }
        return false;
    }

    private static function recover(array $incident, array $event, ?int $entity, bool $webhook): string
    {
        if ($entity !== null && (int) $event['entities_id'] !== $entity) {
            return '';
        }
        if ($event['rule_guid'] !== strtolower($incident['RuleGuid']) || $event['agent_identifier'] !== strtolower($incident['AgentIdentifier'])) {
            return 'skipped';
        }
        if ($incident['Status'] !== 'Closed') {
            return '';
        }
        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) $event['tickets_id']) || $ticket->fields['is_deleted']
            || (int) $ticket->fields['entities_id'] !== (int) $event['entities_id']) {
            return 'skipped';
        }
        if (in_array((int) $ticket->fields['status'], [Ticket::SOLVED, Ticket::CLOSED], true)) {
            return '';
        }
        if (!$webhook && !$ticket->can($ticket->getID(), UPDATE)) {
            return 'skipped';
        }
        $solution = new ITILSolution();
        if (!$solution->add(['itemtype' => 'Ticket', 'items_id' => $ticket->getID(), 'solutiontypes_id' => 0,
            'content' => TemplateRenderer::getInstance()->render('@provconnect/recovery.html.twig', ['incident' => $incident]),
            '_disable_auto_assign' => true])) {
            throw new RuntimeException(__('Ticket solution failed.', 'provconnect'));
        }
        $ticket->getFromDB((int) $event['tickets_id']);
        if (!in_array((int) $ticket->fields['status'], [Ticket::SOLVED, Ticket::CLOSED], true)) {
            throw new RuntimeException(__('The ticket workflow did not accept the solution.', 'provconnect'));
        }
        return 'solved';
    }

}

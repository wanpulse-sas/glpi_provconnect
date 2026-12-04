<?php

use Glpi\Application\View\TemplateRenderer;

if (!defined('GLPI_ROOT')) {
    require __DIR__ . '/../../../inc/includes.php';
}
Session::checkRight('config', UPDATE);
Session::checkRight('ticket', CREATE);
Session::checkRight('ticket', UPDATE);
Plugin::load('provconnect');
if (!Plugin::isPluginActive('provconnect')) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/../inc/monitoring.class.php';
PluginProvconnectMonitoring::dependencies();
$entity = (int) Session::getActiveEntity();
$rules = [];
$selected = [];
$error = '';
$message = '';
$tickets = [];
try {
    $rules = PluginProvconnectMonitoring::rules();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_scalar($_POST['entity'] ?? null) || (string) $_POST['entity'] !== (string) $entity) {
            throw new PluginProvconnectException(__('The selected entity changed. Reload the page.', 'provconnect'));
        }
        $action = $_POST['action'] ?? '';
        if ($action === 'save') {
            PluginProvconnectMonitoring::save($_POST);
            $rules = PluginProvconnectMonitoring::rules();
            $message = __('Monitoring actions saved in ProvConnect.', 'provconnect');
        } elseif ($action === 'sync') {
            $totals = PluginProvconnectMonitoring::run($entity);
            $message = sprintf(__('Created: %d. Resolved: %d. Skipped or failed: %d. See the ProvConnect log for failures.', 'provconnect'), $totals['created'], $totals['solved'], $totals['skipped']);
        } else {
            throw new PluginProvconnectException(__('Unknown monitoring action.', 'provconnect'));
        }
    }
    foreach (PluginProvconnectMonitoring::policies($entity) as $policy) {
        if ($policy['enabled']) {
            $selected[] = $policy['rule_guid'];
        }
    }
    global $DB;
    $tickets = iterator_to_array($DB->request(['FROM' => PluginProvconnectMonitoring::EVENTS,
        'WHERE' => ['source_hash' => PluginProvconnectMonitoring::source(), 'entities_id' => $entity],
        'ORDER' => ['id DESC'], 'LIMIT' => 50]), false);
} catch (PluginProvconnectException|InvalidArgumentException $exception) {
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    Toolbox::logInFile('provconnect', sprintf("Monitoring configuration failed (%s at %s:%d)\n", get_class($exception), basename($exception->getFile()), $exception->getLine()));
    $error = __('Unable to process monitoring settings. Check the plugin update and ProvConnect logs.', 'provconnect');
}
Html::header(__('ProvConnect monitoring ticket rules', 'provconnect'), $_SERVER['PHP_SELF'], 'config', 'plugins');
TemplateRenderer::getInstance()->display('@provconnect/monitoring.html.twig', [
    'rules' => $rules, 'selected' => $selected, 'error' => $error, 'message' => $message,
    'tickets' => $tickets, 'entity' => $entity, 'entity_name' => Dropdown::getDropdownName('glpi_entities', $entity),
    'ticket_form_url' => Ticket::getFormURL(),
    'needs_csrf_token' => version_compare(GLPI_VERSION, '12.0', '<'),
]);
Html::footer();

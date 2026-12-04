<?php

use Glpi\Application\View\TemplateRenderer;

if (!defined('GLPI_ROOT')) {
    require __DIR__ . '/../../../inc/includes.php';
}

Session::checkRight('config', UPDATE);
Plugin::load('provconnect');
if (!Plugin::isPluginActive('provconnect')) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/../inc/connection.class.php';
require_once __DIR__ . '/../inc/config.class.php';
require_once __DIR__ . '/../inc/webhook.class.php';
require_once __DIR__ . '/../inc/inventory.class.php';

$requestedTab = $_GET['tab'] ?? 'connection';
$activeTab = in_array($requestedTab, ['inventory'], true) ? $requestedTab : 'connection';
$stored = PluginProvconnectConfig::load();
$form = $stored;
$message = '';
$success = false;
// GLPI enforces CSRF protection centrally (tokens on 10/11, request origin on 12).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = $_POST;
    if (version_compare(GLPI_VERSION, '11.0', '<')) {
        $input = Toolbox::stripslashes_deep($input);
    }
    try {
        $action = $input['action'] ?? '';
        $activeTab = $action === 'inventory' ? 'inventory' : 'connection';
        if ($action === 'disconnect') {
            $removed = PluginProvconnectWebhook::disconnect();
            $stored = PluginProvconnectConfig::load();
            $form = $stored;
            $message = __('Connection settings and API key removed.', 'provconnect');
            if (!$removed) {
                $message .= ' ' . __('The previous webhook could not be removed from its Manager.', 'provconnect');
            }
            $success = true;
        } elseif ($action === 'inventory') {
            PluginProvconnectInventory::save(($input['inventory_create'] ?? '') === '1');
            $message = __('Inventory settings saved for the active entity.', 'provconnect');
            $success = true;
        } elseif ($action === 'save' || $action === 'test') {
            $settings = PluginProvconnectConfig::fromInput($input, $stored);
            $form = $settings;
            if ($action === 'save') {
                $url = trim(is_string($input['webhook_url'] ?? null) ? $input['webhook_url'] : '');
                $removed = PluginProvconnectWebhook::connect($url, $settings);
                $stored = PluginProvconnectConfig::load();
                $message = __('Connection saved and webhook registered.', 'provconnect');
                if (!$removed) {
                    $message .= ' ' . __('The previous webhook could not be removed from its Manager.', 'provconnect');
                }
                $success = true;
            } else {
                $result = PluginProvconnectConnection::test($settings);
                $message = $result['message'] . ' ' . __('Testing does not save changes.', 'provconnect');
                $success = $result['ok'];
            }
        } else {
            throw new InvalidArgumentException(__('Unknown configuration action.', 'provconnect'));
        }
    } catch (InvalidArgumentException|PluginProvconnectException $exception) {
        $message = $exception->getMessage();
    } catch (Throwable $exception) {
        // Record a useful location without logging messages or traces containing credentials.
        Toolbox::logInFile('provconnect', sprintf(
            "Connection settings failure (%s at %s:%d)\n",
            get_class($exception),
            basename($exception->getFile()),
            $exception->getLine(),
        ));
        $message = __('Unable to process connection settings. Check GLPI configuration storage and the encryption key.', 'provconnect');
    }
}

Html::header(__('ProvConnect settings', 'provconnect'), $_SERVER['PHP_SELF'], 'config', 'plugins');
$integration = Config::getConfigurationValues('plugin:provconnect', ['webhook_url', 'inventory_create', 'inventory_entity']);
$baseParts = parse_url($CFG_GLPI['url_base'] ?? '');
$origin = ($baseParts['scheme'] ?? 'https') . '://' . ($baseParts['host'] ?? 'localhost')
    . (isset($baseParts['port']) ? ':' . $baseParts['port'] : '');
$integration['webhook_url'] = $integration['webhook_url'] ?? $origin . PluginProvconnectWebhook::path();
$webhook = $activeTab === 'connection' ? PluginProvconnectWebhook::deliveryStatus($stored['server_url']) : [];
if (!empty($webhook['last_received'])) {
    $webhook['last_received'] = Html::convDateTime($webhook['last_received']);
}
TemplateRenderer::getInstance()->display('@provconnect/config.html.twig', [
    'active_tab' => $activeTab,
    'form' => ['server_url' => $form['server_url'], 'username' => $form['username']],
    'has_key' => $stored['api_key'] !== '', 'message' => $message, 'success' => $success,
    'needs_csrf_token' => version_compare(GLPI_VERSION, '12.0', '<'),
    'glpi_root' => $CFG_GLPI['root_doc'] ?? '',
    'integration' => $integration, 'webhook' => $webhook, 'active_entity' => (int) Session::getActiveEntity(),
]);
Html::footer();

<?php

use Glpi\Application\View\TemplateRenderer;

if (!defined('GLPI_ROOT')) {
    require __DIR__ . '/../../../inc/includes.php';
}
Session::checkRight('config', UPDATE);
Session::checkRight('computer', READ);
Plugin::load('provconnect');
if (!Plugin::isPluginActive('provconnect')) {
    http_response_code(403);
    exit;
}
foreach (['connection', 'config', 'matcher', 'devices', 'deviceview'] as $class) {
    require_once __DIR__ . '/../inc/' . $class . '.class.php';
}
$rows = [];
$error = '';
$applied = false;
$manual = null;
$statusChange = null;
$criteria = ['hostname'];
$computers = [];
$notice = '';
$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$computerSearch = is_string($_GET['computer_search'] ?? null) ? trim($_GET['computer_search']) : '';
$status = is_string($_GET['status'] ?? null) && in_array($_GET['status'], PluginProvconnectDeviceview::STATUSES, true) ? $_GET['status'] : '';
$sort = is_string($_GET['sort'] ?? null) && array_key_exists($_GET['sort'], PluginProvconnectDeviceview::SORTS) ? $_GET['sort'] : 'potential';
$formUrl = 'devices.php?' . http_build_query(['search' => $search, 'computer_search' => $computerSearch, 'status' => $status, 'sort' => $sort]);
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        Session::checkRight('computer', UPDATE);
        if (!isset($_POST['entity']) || !is_scalar($_POST['entity'])
            || (string) $_POST['entity'] !== (string) Session::getActiveEntity()) {
            throw new InvalidArgumentException(__('The selected entity changed. Reload the page before matching.', 'provconnect'));
        }
        $action = $_POST['action'] ?? '';
        if ($action === 'settings') {
            if (!is_array($_POST['criteria'] ?? [])) {
                throw new InvalidArgumentException(__('Invalid identification settings.', 'provconnect'));
            }
            PluginProvconnectDevices::saveCriteria($_POST['criteria'] ?? [], (int) Session::getActiveEntity());
            $notice = __('Automatic identification settings saved. Existing associations are preserved.', 'provconnect');
        } elseif ($action === 'manual') {
            $id = filter_var($_POST['computer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || !is_string($_POST['device_guid'] ?? null)) {
                throw new InvalidArgumentException(__('Choose a device and a GLPI computer.', 'provconnect'));
            }
            $manual = ['guid' => strtolower(trim($_POST['device_guid'])), 'computer_id' => $id,
                'replace_previous_manager' => ($_POST['replace_previous_manager'] ?? '') === '1'];
            $notice = __('Manual matching processed. Check the selected device result below.', 'provconnect');
        } elseif (in_array($action, PluginProvconnectDevices::MATCHING_STATUS_ACTIONS, true)) {
            $guid = is_string($_POST['device_guid'] ?? null) ? strtolower(trim($_POST['device_guid'])) : '';
            $source = $_POST['manager_source'] ?? null;
            $id = filter_var($_POST['linked_computer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($id === false || !is_string($source) || !preg_match('/\A[0-9a-f]{64}\z/', $source)
                || !preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $guid)) {
                throw new InvalidArgumentException(__('Invalid matching status change. Reload the page and try again.', 'provconnect'));
            }
            $statusChange = ['action' => $action, 'guid' => $guid, 'source' => $source, 'computer_id' => $id];
        } elseif ($action === 'match') {
            $applied = true;
        } else {
            throw new InvalidArgumentException(__('Unknown device matching action.', 'provconnect'));
        }
    }
    $criteria = PluginProvconnectDevices::criteria((int) Session::getActiveEntity());
    $rows = PluginProvconnectDevices::list($applied, $manual, $statusChange);
    $computers = PluginProvconnectDevices::computers((int) Session::getActiveEntity());
} catch (InvalidArgumentException|PluginProvconnectException $exception) {
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    Toolbox::logInFile('provconnect', sprintf("Device listing failed (%s at %s:%d)\n", get_class($exception), basename($exception->getFile()), $exception->getLine()));
    $error = __('Unable to load devices. Check the plugin update, API permissions and GLPI logs.', 'provconnect');
}
$entityName = Dropdown::getDropdownName('glpi_entities', Session::getActiveEntity());
$computerFormUrl = Computer::getFormURL();
$totalRows = count($rows);
$rows = PluginProvconnectDeviceview::rows($rows, $search, $status, $sort);
$computers = array_values(array_filter($computers, static function (array $computer) use ($computerSearch): bool {
    return PluginProvconnectDeviceview::contains($computer['name'], $computerSearch);
}));
usort($computers, static function (array $left, array $right): int {
    $order = strnatcasecmp($left['name'], $right['name']);
    return $order !== 0 ? $order : (int) $left['id'] <=> (int) $right['id'];
});
$statusMessage = __('Preview only. Associations have not been changed.', 'provconnect');
if ($applied) {
    $statusMessage = __('Automatic matching completed. See each result below.', 'provconnect');
} elseif ($manual !== null) {
    $statusMessage = __('Manual matching completed. See the selected device below.', 'provconnect');
} elseif ($statusChange !== null && $error === '') {
    $messages = [
        'unlink_and_exclude' => __('Device unlinked and excluded from automatic matching.', 'provconnect'),
        'allow_matching' => __('Automatic matching is allowed for this device again.', 'provconnect'),
        'exclude' => __('Device excluded from automatic matching.', 'provconnect'),
    ];
    $statusMessage = $messages[$statusChange['action']];
}
Html::header(__('Device matching', 'provconnect'), $_SERVER['PHP_SELF'], 'config', 'plugins');
TemplateRenderer::getInstance()->display('@provconnect/devices.html.twig', [
    'rows' => $rows, 'computers' => $computers, 'criteria' => $criteria,
    'error' => $error, 'notice' => $notice, 'status_message' => $statusMessage,
    'total_rows' => $totalRows, 'entity' => (int) Session::getActiveEntity(),
    'entity_name' => $entityName, 'computer_form_url' => $computerFormUrl,
    'form_url' => $formUrl, 'search' => $search, 'computer_search' => $computerSearch,
    'status' => $status, 'sort' => $sort, 'can_update' => Session::haveRight('computer', UPDATE),
    'manager_source' => hash('sha256', PluginProvconnectConfig::load()['server_url']),
    'fields' => PluginProvconnectIdentification::FIELDS,
    'statuses' => PluginProvconnectDeviceview::STATUSES, 'sorts' => PluginProvconnectDeviceview::SORTS,
    'needs_csrf_token' => version_compare(GLPI_VERSION, '12.0', '<'),
]);
Html::footer();

<?php

use Glpi\Application\View\TemplateRenderer;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;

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
$computers = [];
$connection = ['server_url' => ''];
$error = '';
$applied = false;
$manual = null;
$statusChange = null;
$criteria = ['hostname'];
$notice = '';
$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$computerSearch = is_string($_GET['computer_search'] ?? null) ? trim($_GET['computer_search']) : '';
$statuses = PluginProvconnectDeviceview::selectedStatuses($_GET['statuses'] ?? $_GET['status'] ?? null, ($_GET['filters_applied'] ?? null) === '1');
$sort = is_string($_GET['sort'] ?? null) && array_key_exists($_GET['sort'], PluginProvconnectDeviceview::SORTS) ? $_GET['sort'] : 'potential';
$entity = (int) Session::getActiveEntity();
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$query = [
    'search' => $search, 'computer_search' => $computerSearch, 'statuses' => $statuses, 'sort' => $sort, 'filters_applied' => '1',
];
try {
    if ($isPost) {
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
    $criteria = PluginProvconnectDevices::criteria($entity);
    $connection = PluginProvconnectConfig::load();
    $scope = hash('sha256', serialize([$entity, Session::getLoginUserID(), $_SESSION['glpilanguage'] ?? '', $connection, $criteria]));
    $storage = new FilesystemAdapter('provconnect_matching_selection', 0, GLPI_CACHE_DIR);
    $cache = new Psr16Cache($storage);
    $results = $isPost || ($_GET['refresh'] ?? null) === '1' ? null : $cache->get($scope);
    if ($results === null) {
        $rows = PluginProvconnectDevices::list($applied, $manual, $statusChange);
        $computers = PluginProvconnectDevices::computers($entity);
        if ($connection !== PluginProvconnectConfig::load()) {
            throw new PluginProvconnectException(__('The configured manager changed during retrieval. Reload the page and try again.', 'provconnect'));
        }
        $storage->prune();
        $cache->set($scope, [$rows, $computers], 120);
    } else {
        [$rows, $computers] = $results;
    }
} catch (InvalidArgumentException|PluginProvconnectException $exception) {
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    Toolbox::logInFile('provconnect', sprintf("Device listing failed (%s at %s:%d)\n", get_class($exception), basename($exception->getFile()), $exception->getLine()));
    $error = __('Unable to load devices. Check the plugin update, API permissions and GLPI logs.', 'provconnect');
}
$entityName = Dropdown::getDropdownName('glpi_entities', $entity);
$computerFormUrl = Computer::getFormURL();
$formUrl = 'devices.php?' . http_build_query($query);
$statusCounts = array_count_values(array_column($rows, 'status'));
$matchCount = count(PluginProvconnectDeviceview::rows($rows, $search, $statuses, $sort));
$deviceChoices = PluginProvconnectDeviceview::rows($rows, '', PluginProvconnectDeviceview::STATUSES, $sort);
$requestedDevice = is_string($_GET['selected_device'] ?? null) ? $_GET['selected_device'] : '';
$selectedGuid = $manual['guid'] ?? $statusChange['guid'] ?? $requestedDevice;
$selected = null;
if ($isPost && $selectedGuid !== '') {
    $selectedIndex = array_search($selectedGuid, array_column($rows, 'guid'), true);
    if ($selectedIndex !== false) {
        $selected = $rows[$selectedIndex];
    }
}
foreach ($deviceChoices as &$device) {
    $device['actions'] = PluginProvconnectDeviceview::actions($device);
    $device['search_text'] = PluginProvconnectDeviceview::searchText($device);
}
unset($device);
usort($computers, static function (array $left, array $right): int {
    return strnatcasecmp($left['name'], $right['name']) ?: ((int) $left['id'] <=> (int) $right['id']);
});
$statusMessage = '';
if ($applied) {
    $statusMessage = __('Automatic matching completed.', 'provconnect');
} elseif ($manual !== null && $error === '') {
    $statusMessage = ($selected['status'] ?? null) === 'Linked'
        ? __('Manual association saved.', 'provconnect')
        : __('Manual association was not saved. Check the selected device.', 'provconnect');
} elseif ($statusChange !== null && $error === '') {
    $messages = [
        'unlink_and_exclude' => __('Device unlinked and excluded from automatic matching.', 'provconnect'),
        'allow_matching' => __('Automatic matching is allowed for this device again.', 'provconnect'),
        'exclude' => __('Device excluded from automatic matching.', 'provconnect'),
    ];
    $statusMessage = $messages[$statusChange['action']];
}
$scriptUrl = version_compare(GLPI_VERSION, '11.0', '<') ? '../public/js/device-matching.js' : '../js/device-matching.js';
$scriptVersion = substr(hash_file('sha256', __DIR__ . '/../public/js/device-matching.js'), 0, 12);
Html::header(__('Device matching', 'provconnect'), $_SERVER['PHP_SELF'], 'config', 'plugins');
TemplateRenderer::getInstance()->display('@provconnect/devices.html.twig', [
    'rows' => $deviceChoices, 'computers' => $computers, 'criteria' => $criteria, 'selected_guid' => $selectedGuid,
    'keep_selection' => $selected !== null,
    'error' => $error, 'notice' => $notice, 'status_message' => $statusMessage,
    'match_count' => $matchCount, 'total_count' => count($rows), 'status_counts' => $statusCounts,
    'hostname_counts' => array_count_values(array_column($rows, 'hostname')),
    'refresh_url' => $formUrl . '&refresh=1', 'entity' => $entity,
    'entity_name' => $entityName, 'computer_form_url' => $computerFormUrl,
    'form_url' => $formUrl, 'search' => $search, 'computer_search' => $computerSearch,
    'selected_statuses' => $statuses, 'sort' => $sort, 'can_update' => Session::haveRight('computer', UPDATE),
    'manager_source' => hash('sha256', $connection['server_url']),
    'fields' => PluginProvconnectIdentification::FIELDS, 'status_descriptions' => PluginProvconnectDeviceview::statusDescriptions(),
    'show_manual_association' => $manual !== null || $statusChange !== null,
    'matching_script_url' => $scriptUrl . '?v=' . $scriptVersion,
    'needs_csrf_token' => version_compare(GLPI_VERSION, '12.0', '<'),
]);
Html::footer();

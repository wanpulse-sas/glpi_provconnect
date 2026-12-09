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
foreach (['connection', 'config', 'matcher', 'devices', 'deviceview', 'matchingpage'] as $class) {
    require_once __DIR__ . '/../inc/' . $class . '.class.php';
}
$pages = [];
$error = '';
$applied = false;
$manual = null;
$statusChange = null;
$criteria = ['hostname'];
$notice = '';
$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$computerSearch = is_string($_GET['computer_search'] ?? null) ? trim($_GET['computer_search']) : '';
$status = is_string($_GET['status'] ?? null) && in_array($_GET['status'], PluginProvconnectDeviceview::STATUSES, true) ? $_GET['status'] : '';
$sort = is_string($_GET['sort'] ?? null) && array_key_exists($_GET['sort'], PluginProvconnectDeviceview::SORTS) ? $_GET['sort'] : 'potential';
$entity = (int) Session::getActiveEntity();
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$query = [
    'search' => $search, 'computer_search' => $computerSearch, 'status' => $status, 'sort' => $sort,
    'page' => filter_var($_GET['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1,
    'computer_page' => filter_var($_GET['computer_page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1,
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
    $criteria = PluginProvconnectDevices::criteria($entity);
    $connection = PluginProvconnectConfig::load();
    $scope = hash('sha256', serialize([$entity, Session::getLoginUserID(), $_SESSION['glpilanguage'] ?? '', $connection, $criteria]));
    $storage = new FilesystemAdapter('provconnect_matching', 0, GLPI_CACHE_DIR);
    $matchingPage = new PluginProvconnectMatchingpage(new Psr16Cache($storage));
    $pages = $matchingPage->load($scope, $query, static function () use ($entity, $applied, $manual, $statusChange, $connection, $storage): array {
        $rows = PluginProvconnectDevices::list($applied, $manual, $statusChange);
        $computers = PluginProvconnectDevices::computers($entity);
        if ($connection !== PluginProvconnectConfig::load()) {
            throw new PluginProvconnectException(__('The configured manager changed during retrieval. Reload the page and try again.', 'provconnect'));
        }
        $storage->prune();
        return [$rows, $computers];
    }, $isPost || ($_GET['refresh'] ?? null) === '1');
} catch (InvalidArgumentException|PluginProvconnectException $exception) {
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    Toolbox::logInFile('provconnect', sprintf("Device listing failed (%s at %s:%d)\n", get_class($exception), basename($exception->getFile()), $exception->getLine()));
    $error = __('Unable to load devices. Check the plugin update, API permissions and GLPI logs.', 'provconnect');
}
$entityName = Dropdown::getDropdownName('glpi_entities', $entity);
$computerFormUrl = Computer::getFormURL();
$query['page'] = $pages['devices']['current'] ?? 1;
$query['computer_page'] = $pages['computers']['current'] ?? 1;
$formUrl = 'devices.php?' . http_build_query($query);
$pagination = static function (array $page, string $parameter) use ($query): array {
    $current = $page['current'];
    $page['previous_url'] = $current > 1 ? 'devices.php?' . http_build_query(array_replace($query, [$parameter => $current - 1])) : '';
    $page['next_url'] = $current < $page['pages'] ? 'devices.php?' . http_build_query(array_replace($query, [$parameter => $current + 1])) : '';
    unset($page['items']);
    return $page;
};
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
    'rows' => $pages['devices']['items'] ?? [], 'computers' => $pages['computers']['items'] ?? [], 'criteria' => $criteria,
    'error' => $error, 'notice' => $notice, 'status_message' => $statusMessage,
    'device_pagination' => isset($pages['devices']) ? $pagination($pages['devices'], 'page') : [],
    'computer_pagination' => isset($pages['computers']) ? $pagination($pages['computers'], 'computer_page') : [],
    'refresh_url' => $formUrl . '&refresh=1', 'entity' => $entity,
    'entity_name' => $entityName, 'computer_form_url' => $computerFormUrl,
    'form_url' => $formUrl, 'search' => $search, 'computer_search' => $computerSearch,
    'status' => $status, 'sort' => $sort, 'can_update' => Session::haveRight('computer', UPDATE),
    'manager_source' => hash('sha256', PluginProvconnectConfig::load()['server_url']),
    'fields' => PluginProvconnectIdentification::FIELDS,
    'statuses' => PluginProvconnectDeviceview::STATUSES, 'sorts' => PluginProvconnectDeviceview::SORTS,
    'needs_csrf_token' => version_compare(GLPI_VERSION, '12.0', '<'),
]);
Html::footer();

<?php

use Glpi\Application\View\TemplateRenderer;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

if (!defined('GLPI_ROOT')) {
    require __DIR__ . '/../../../inc/includes.php';
}
Session::checkRight('config', UPDATE);
Plugin::load('provconnect');
$language = $_SESSION['glpilanguage'] ?? 'en_GB';
try {
    Session::loadLanguage('fr_FR');
    $labels = [
        'Connection & synchronization' => 'Connexion et synchronisation',
        'Inventory synchronization' => 'Synchronisation de l’inventaire',
        'Monitoring tickets' => 'Tickets de supervision',
        'Device matching' => 'Association des appareils',
    ];
    foreach ($labels as $english => $french) {
        if (__($english, 'provconnect') !== $french) {
            throw new RuntimeException('Missing French navigation translation: ' . $english);
        }
    }
    ob_start();
    TemplateRenderer::getInstance()->display('@provconnect/navigation.html.twig', ['active_tab' => 'inventory']);
    $html = ob_get_clean();
    if (substr_count($html, 'aria-current="page"') !== 1 || substr_count($html, 'class="nav-item"') !== 4
        || strpos($html, 'href="config.php?tab=inventory" aria-current="page"') === false
        || strpos($html, 'href="config.php?tab=deployment"') !== false) {
        throw new RuntimeException('Navigation must expose four V1 links and identify the selected page.');
    }

    $rules = [
        ['Guid' => '5453c70f-282f-427c-b095-7ca55737b964', 'Name' => 'Opening rule', 'GlpiOnOpening' => true, 'GlpiOnClosing' => false],
        ['Guid' => '8d74af2a-0465-4c6e-8253-ed0e65779346', 'Name' => 'Closing rule', 'GlpiOnOpening' => false, 'GlpiOnClosing' => true],
    ];
    $renderer = TemplateRenderer::getInstance();
    $html = $renderer->render('@provconnect/monitoring.html.twig', [
        'entity' => 1, 'entity_name' => 'Test entity', 'rules' => $rules, 'selected' => [], 'tickets' => [],
        'needs_csrf_token' => true, 'message' => '', 'error' => '',
    ]);
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    if ($xpath->query('//table/tbody/tr')->length !== count($rules)) {
        throw new RuntimeException('The monitoring table must have one row per rule.');
    }
    foreach ($rules as $rule) {
        $form = 'pc-rule-form-' . $rule['Guid'];
        $row = "//tr[td/form[@id='$form']]";
        $opens = $xpath->query("$row/td/input[@form='$form'][@name='open'][@checked]")->length === 1;
        $closes = $xpath->query("$row/td/input[@form='$form'][@name='close'][@checked]")->length === 1;
        if ($opens !== $rule['GlpiOnOpening'] || $closes !== $rule['GlpiOnClosing']
            || $xpath->query("$row/td/input[@form='$form'][@type='checkbox']")->length !== 2
            || $xpath->query("$row/td/form/input[@name='_glpi_csrf_token']")->length !== 1
            || $xpath->query("$row/td/form/button[@name='action'][@value='save']")->length !== 1) {
            throw new RuntimeException('A monitoring row must submit only its own rule actions.');
        }
    }
    $connection = ['active_tab' => 'connection', 'form' => ['server_url' => '', 'username' => ''], 'has_key' => true,
        'message' => '', 'needs_csrf_token' => false, 'integration' => ['webhook_url' => 'https://glpi.example.test/callback']];
    foreach ([
        ['registered', null, 'Waiting for a successful delivery.'],
        ['registered', '01-12-2026 12:00', 'Last successful delivery'],
        ['invalid_url', null, 'HTTPS URL required'],
        ['not_registered', null, 'Not registered'],
    ] as [$state, $delivery, $label]) {
        $html = $renderer->render('@provconnect/config.html.twig', $connection + ['webhook' => ['state' => $state, 'last_received' => $delivery]]);
        if (strpos($html, __($label, 'provconnect')) === false || strpos($html, __('Saved in GLPI', 'provconnect')) === false
            || ($delivery !== null && strpos($html, $delivery) === false)) {
            throw new RuntimeException('The connection page does not clearly show the saved key and webhook status.');
        }
    }
    require_once Plugin::getPhpDir('provconnect') . '/inc/deviceview.class.php';
    require_once Plugin::getPhpDir('provconnect') . '/inc/matchingpage.class.php';
    $builds = 0;
    $buildMatchingPage = static function () use (&$builds): array {
        $builds++;
        $devices = [];
        $computers = [];
        for ($number = 1; $number <= 5105; $number++) {
            $computers[] = ['id' => $number, 'name' => 'Workstation ' . $number];
            $devices[] = [
                'guid' => 'fixture-' . $number, 'hostname' => 'Device ' . $number,
                'ip' => '', 'mac' => '', 'serial' => '', 'computer' => null, 'status' => 'Unmatched',
            ];
        }
        $devices[5099]['status'] = 'Ready';
        $devices[5099]['computer'] = $computers[5099];
        return [$devices, $computers];
    };
    $matchingPage = new PluginProvconnectMatchingpage(new Psr16Cache(new ArrayAdapter()));
    $query = ['search' => '', 'status' => '', 'sort' => 'name', 'page' => 1, 'computer_search' => '', 'computer_page' => 1];
    $first = $matchingPage->load('matching', $query, $buildMatchingPage, false);
    $last = $matchingPage->load('matching', array_replace($query, ['page' => 200, 'computer_page' => 2]), $buildMatchingPage, false);
    $filtered = $matchingPage->load('matching', array_replace($query, [
        'search' => 'workstation 5100', 'status' => 'Ready', 'sort' => 'potential',
        'page' => 12, 'computer_search' => 'WORKSTATION 5100',
    ]), $buildMatchingPage, false);
    $priority = $matchingPage->load('matching', array_replace($query, ['sort' => 'potential']), $buildMatchingPage, false);
    if ($builds !== 1 || count($first['devices']['items']) !== 50 || $first['devices']['total'] !== 5105
        || $last['devices']['current'] !== 103 || $last['devices']['first'] !== 5101 || count($last['devices']['items']) !== 5
        || $last['computers']['items'][0]['id'] !== 51 || $filtered['devices']['total'] !== 1 || $filtered['devices']['current'] !== 1
        || $filtered['devices']['items'][0]['guid'] !== 'fixture-5100' || $filtered['computers']['items'][0]['id'] !== 5100
        || $priority['devices']['items'][0]['guid'] !== 'fixture-5100') {
        throw new RuntimeException('Matching pagination must use the whole result set and reuse the snapshot across navigation and filters.');
    }
    $html = $renderer->render('@provconnect/pagination.html.twig', [
        'page' => ['pages' => 103, 'current' => 2, 'previous_url' => 'devices.php?page=1&search=fixture',
            'next_url' => 'devices.php?page=3&search=fixture'],
        'label' => 'Devices',
    ]);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    if ($xpath->evaluate('string(//nav/a[@rel="next"]/@href)') !== 'devices.php?page=3&search=fixture'
        || $xpath->evaluate('string(//nav/a[@rel="prev"]/@href)') !== 'devices.php?page=1&search=fixture') {
        throw new RuntimeException('Matching pagination links must retain the filters.');
    }
    $matchingPage->load('matching', $query, $buildMatchingPage, true);
    if ($builds !== 2) {
        throw new RuntimeException('An explicit matching refresh must rebuild the snapshot.');
    }
    echo 'Settings UI checks passed, including device matching pagination across 5,105 devices.';
} finally {
    Session::loadLanguage($language);
}

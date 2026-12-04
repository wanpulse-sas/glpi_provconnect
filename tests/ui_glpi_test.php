<?php

use Glpi\Application\View\TemplateRenderer;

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
    echo 'Settings UI checks passed: navigation, French translations, compact rule rows and connection status.';
} finally {
    Session::loadLanguage($language);
}

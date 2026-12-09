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
    require_once Plugin::getPhpDir('provconnect') . '/inc/deviceview.class.php';
    $rows = [
        ['guid' => 'linked', 'hostname' => 'Poste associé', 'status' => 'Linked', 'reason' => 'Association existante.', 'search_text' => 'Poste associé',
            'computer' => ['name' => 'Poste GLPI', 'id' => 28], 'linked_computer_id' => 28, 'matching_excluded' => false],
        ['guid' => 'unmatched', 'hostname' => 'Autre poste', 'status' => 'Unmatched', 'reason' => 'Aucune correspondance.', 'search_text' => 'Autre poste',
            'computer' => null, 'linked_computer_id' => 0, 'matching_excluded' => false],
    ];
    foreach ($rows as &$row) {
        $row['actions'] = PluginProvconnectDeviceview::actions($row);
    }
    unset($row);
    $matchingView = [
        'entity' => 1, 'entity_name' => 'Test entity', 'form_url' => 'devices.php', 'refresh_url' => 'devices.php?refresh=1',
        'error' => '', 'notice' => '', 'status_message' => '', 'rows' => $rows, 'computers' => [], 'criteria' => [],
        'fields' => [], 'status_descriptions' => PluginProvconnectDeviceview::statusDescriptions(),
        'status_counts' => ['Unmatched' => 1, 'Linked' => 1], 'match_count' => 1, 'total_count' => 2, 'hostname_counts' => [],
        'selected_statuses' => PluginProvconnectDeviceview::DEFAULT_STATUSES, 'keep_selection' => true, 'show_manual_association' => false,
        'can_update' => true, 'needs_csrf_token' => true, 'search' => 'Équipement', 'sort' => 'name',
        'computer_search' => 'Poste', 'manager_source' => '', 'selected_guid' => 'linked',
        'computer_form_url' => '/front/computer.form.php', 'matching_script_url' => '../js/device-matching.js',
    ];
    $html = $renderer->render('@provconnect/devices.html.twig', $matchingView);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $checkboxes = $xpath->query('//fieldset[@id="matching-status-filters"]//input[@type="checkbox"]');
    $checked = [];
    foreach ($checkboxes as $checkbox) {
        if ($checkbox->hasAttribute('checked')) {
            $checked[] = $checkbox->getAttribute('value');
        }
    }
    sort($checked);
    if ($checkboxes->length !== 6 || $checked !== ['Ambiguous', 'Conflict', 'Unmatched']
        || $xpath->query('//table | //form[@method="get"]')->length !== 0
        || $xpath->query('//select[@id="manual-device" and @form="manual-association"]/option[@selected and @value="linked" and @data-actions="unlink_and_exclude"]')->length !== 1
        || $xpath->query('//button[@form="manual-association" and @data-matching-action and @formnovalidate]')->length !== 3
        || $xpath->query('//form[@id="manual-association"]/input[@name="_glpi_csrf_token"]')->length !== 1
        || $xpath->query('//fieldset[@id="matching-computer-fields" and @disabled]//button[@value="manual" and @disabled]')->length !== 1
        || strpos($html, 'Sélectionnez d’abord un appareil ProvConnect.') === false) {
        throw new RuntimeException('Manual association must show device filters and actions together, guide computer selection and keep bulk matching separate.');
    }
    $automatic = $xpath->query('//section[@aria-labelledby="automatic-matching-heading" and .//button[@value="match"]]')->item(0);
    if ($automatic === null || $xpath->query('following-sibling::details[@id="manual-association-panel" and not(@open)]//form[@id="manual-association"]', $automatic)->length !== 1) {
        throw new RuntimeException('Automatic matching must appear above the folded manual association form.');
    }
    $matchingView['show_manual_association'] = true;
    $html = $renderer->render('@provconnect/devices.html.twig', $matchingView);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    if ((new DOMXPath($document))->query('//details[@id="manual-association-panel" and @open]')->length !== 1) {
        throw new RuntimeException('Manual association must stay open after submitting a device action.');
    }
    echo 'Settings UI checks passed, including matching form order, default statuses and French labels.';
} finally {
    Session::loadLanguage($language);
}

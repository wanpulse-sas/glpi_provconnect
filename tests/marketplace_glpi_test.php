<?php

use Glpi\Application\View\TemplateRenderer;

if (!defined('GLPI_ROOT')) {
    require __DIR__ . '/../../../inc/includes.php';
}
Session::checkRight('config', UPDATE);
Plugin::load('provconnect');
require_once Plugin::getPhpDir('provconnect') . '/inc/connection.class.php';
require_once Plugin::getPhpDir('provconnect') . '/inc/config.class.php';
PluginProvconnectConfig::save(['server_url' => 'https://manager.example.test', 'username' => 'integration', 'api_key' => 'test-key']);
global $DB;
if ($DB->fieldExists('glpi_computers', 'provconnect')) {
    throw new RuntimeException('A fresh installation must not modify the core computer schema.');
}
$renderer = TemplateRenderer::getInstance();
foreach (glob(Plugin::getPhpDir('provconnect') . '/templates/*.twig') as $template) {
    $renderer->getEnvironment()->load('@provconnect/' . basename($template));
}
$language = $_SESSION['glpilanguage'] ?? 'en_GB';
try {
    Session::loadLanguage('fr_FR');
    if (__('Manual association', 'provconnect') !== 'Association manuelle') {
        throw new RuntimeException('French catalogue was not loaded by GLPI.');
    }
} finally {
    Session::loadLanguage($language);
}
echo 'Marketplace schema and Twig checks passed.';

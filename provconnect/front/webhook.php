<?php

// GLPI 10's direct-script bootstrap; 11/12 use the stateless path registered in setup.php.
if (!defined('GLPI_ROOT')) {
    define('GLPI_ROOT', dirname(__DIR__, 3));
    $AJAX_INCLUDE = 1;
    define('GLPI_USE_CSRF_CHECK', false);
    require GLPI_ROOT . '/inc/includes.php';
}
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
if (!Plugin::isPluginActive('provconnect')) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/../inc/webhook.class.php';
try {
    $body = file_get_contents('php://input', false, null, 0, 1025);
    http_response_code(PluginProvconnectWebhook::receive(
        $body === false ? '' : $body,
        $_SERVER['HTTP_X_PROVCONNECT_TIMESTAMP'] ?? '',
        $_SERVER['HTTP_X_PROVCONNECT_SIGNATURE'] ?? '',
    ));
} catch (Throwable $exception) {
    Toolbox::logInFile('provconnect', sprintf("Webhook receiver failed (%s)\n", get_class($exception)));
    http_response_code(503);
}

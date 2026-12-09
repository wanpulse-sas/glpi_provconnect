<?php

// Explicit allowlist: tests, credentials and development dependencies never ship.
$root = dirname(__DIR__);
$plugin = $root . '/provconnect';
preg_match("/define\('PROVCONNECT_VERSION', '([^']+)'\)/", file_get_contents($plugin . '/setup.php'), $matches);
$version = $matches[1] ?? '';
if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
    throw new RuntimeException('Invalid release version.');
}
$xml = simplexml_load_file($plugin . '/provconnect.xml');
if ((string) $xml->key !== 'provconnect' || (string) $xml->versions->version[0]->num !== $version) {
    throw new RuntimeException('Release metadata and setup.php disagree.');
}
$directory = $root . '/dist';
if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
    throw new RuntimeException('Unable to create the release directory.');
}
$base = $directory . '/glpi-provconnect-' . $version;
foreach (['.tar', '.tar.gz', '.tar.gz.sha256'] as $suffix) {
    if (is_file($base . $suffix)) {
        unlink($base . $suffix);
    }
}
$archive = new PharData($base . '.tar');
foreach (['setup.php', 'hook.php', 'provconnect.xml', 'logo.png', 'front/config.php', 'front/devices.php', 'front/monitoring.php', 'front/webhook.php', 'public/js/device-matching.js'] as $file) {
    $archive->addFile($plugin . '/' . $file, 'provconnect/' . $file);
}
foreach (['inc', 'templates', 'locales'] as $subdirectory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin . '/' . $subdirectory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isLink() || !$file->isFile()) {
            continue;
        }
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($plugin) + 1));
        $archive->addFile($file->getPathname(), 'provconnect/' . $relative);
    }
}
foreach (['LICENSE', 'README.md', 'CHANGELOG.md', 'docs/provconnect-webhooks.md'] as $file) {
    $archive->addFile($root . '/' . $file, 'provconnect/' . $file);
}
$archive->compress(Phar::GZ);
unset($archive);
unlink($base . '.tar');
file_put_contents($base . '.tar.gz.sha256', hash_file('sha256', $base . '.tar.gz') . '  ' . basename($base) . ".tar.gz\n");
echo $base . ".tar.gz\n";

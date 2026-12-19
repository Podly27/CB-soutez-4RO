<?php
// Only for local development and CI. Never replace a server configuration.
$root = dirname(__DIR__);
$path = $root . '/.env';
if (file_exists($path)) {
    return;
}

$template = file_get_contents($root . '/.env.example');
if ($template === false) {
    throw new RuntimeException('Missing local environment template');
}
foreach (['APP_KEY', 'CTVERO_API_ADMIN_SECRET'] as $name) {
    $template = preg_replace("/^{$name}=$/m", $name . '=' . bin2hex(random_bytes(16)), $template, -1, $count);
    if ($count !== 1) {
        throw new RuntimeException("Expected one empty $name in .env.example");
    }
}
umask(0077);
$file = fopen($path, 'x');
if (!$file || fwrite($file, $template) !== strlen($template)) {
    throw new RuntimeException('Cannot initialize local .env');
}
fclose($file);

<?php
// Standalone configuration test. Never read credentials from the environment.
function env($key, $default = null) {
    global $fixture;
    return $fixture[$key] ?? $default;
}

$host = ['RECAPTCHA_SITE_KEY' => 'host-site', 'RECAPTCHA_SECRET_KEY' => 'host-secret'];
$custom = ['CTVERO_RECAPTCHA_SITE_KEY' => 'custom-site', 'CTVERO_RECAPTCHA_SECRET' => 'custom-secret'];
foreach ([
    [[], null, null],
    [$host, 'host-site', 'host-secret'],
    [$custom + $host, 'custom-site', 'custom-secret'],
    [['CTVERO_RECAPTCHA_SITE_KEY' => ''], '', null],
    [['CTVERO_RECAPTCHA_SITE_KEY' => ''] + $host, '', null],
    [['CTVERO_RECAPTCHA_SITE_KEY' => 'enterprise'] + $host, 'enterprise', null],
    [['RECAPTCHA_SITE_KEY' => 'incomplete'], null, null],
    [['RECAPTCHA_SECRET_KEY' => 'incomplete'], null, null],
] as [$fixture, $expectedSite, $expectedSecret]) {
    $config = require __DIR__.'/../config/ctvero.php';
    if ($config['recaptchaSiteKey'] !== $expectedSite || $config['recaptchaSecret'] !== $expectedSecret) {
        throw new RuntimeException('Unexpected reCAPTCHA configuration');
    }
}
echo "reCAPTCHA configuration checks passed\n";

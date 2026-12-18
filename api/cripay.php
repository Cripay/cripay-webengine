<?php

/**
 * Cripay's webhook endpoint: https://<your site>/api/cripay.php. Paste this address in the Cripay console →
 * Developers → Webhooks. See includes/cripay/src/Webhook.php for what it does.
 *
 * @license MIT
 */

define('access', 'api');

$cripayStatus = 500;
$cripayBody = 'error';
try {
    if (!@include_once(rtrim(str_replace('\\', '/', dirname(__DIR__)), '/') . '/includes/webengine.php')) {
        throw new Exception('Could not load WebEngine.');
    }
    require_once __PATH_INCLUDES__ . 'cripay/webengine.php';
    try {
        $cripay = cripay_webengine();
    } catch (\Throwable $cripayException) {
        cripay_webengine_log('Cripay: the module could not reach its tables, Cripay retries the event: ' . $cripayException->getMessage());
        throw $cripayException;
    }
    [$cripayStatus, $cripayBody] = \Cripay\WebEngine\Webhook::handle(
        (string) file_get_contents('php://input'),
        $_SERVER,
        $cripay['settings'],
        $cripay['store'],
        $cripay['site'],
        time(),
        'cripay_webengine_log'
    );
} catch (\Throwable $cripayException) {
    $cripayStatus = 500;
    $cripayBody = 'error';
}

while (ob_get_level() > 0) {
    ob_end_clean();
}
http_response_code($cripayStatus);
header('Content-Type: text/plain; charset=utf-8');
echo $cripayBody;
exit;

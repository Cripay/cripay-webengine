<?php

/**
 * The player's page, /donation/cripay/ (loaded by WebEngine's module handler): the credit packages with a pay button
 * each, the status of an order (/donation/cripay/order/<id>/), and the account's latest orders. Pressing a button opens
 * the package's Cripay payment and sends the player to its checkout.
 *
 * @license MIT
 */

defined('access') or die('Direct access not allowed!');

if (!isLoggedIn()) {
    redirect(1, 'login');
}

require_once __PATH_INCLUDES__ . 'cripay/webengine.php';

echo '<div class="page-title"><span>Pay with crypto</span></div>';

try {
    $cripay = cripay_webengine();
} catch (\Throwable $cripayException) {
    cripay_webengine_log('Cripay: the module could not reach its tables: ' . $cripayException->getMessage());
    message('error', 'Crypto payments are not available right now. Try again later.');

    return;
}
$cripaySettings = $cripay['settings'];
$cripayStore = $cripay['store'];
$cripayPage = __BASE_URL__ . 'donation/cripay/';
$cripayAccount = [
    'account_id' => (int) $_SESSION['userid'],
    'username' => (string) $_SESSION['username'],
];
$cripayError = '';

if ($cripaySettings['ready'] && strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['cripay_package'])) {
    if (!cripay_webengine_token_ok()) {
        $cripayError = 'The form expired. Press the button again.';
    } else {
        $cripayResult = \Cripay\WebEngine\Purchase::start(
            $cripaySettings,
            $cripayStore,
            $cripayAccount + ['email' => $cripayStore->accountEmail($cripayAccount['account_id'])],
            is_string($_POST['cripay_package']) ? $_POST['cripay_package'] : '',
            ['site' => $cripay['site'], 'return' => $cripayPage . 'order/{order}/', 'back' => $cripayPage],
            time(),
            'cripay_webengine_log'
        );
        if ($cripayResult['ok']) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Location: ' . $cripayResult['url'], true, 303);
            exit;
        }
        $cripayErrors = [
            'package' => 'Choose one of the packages.',
            'rate_unavailable' => 'The exchange rate is not available right now. Try again in a few minutes.',
            'unsupported_currency' => 'This price cannot be paid in crypto. Contact the server team.',
            'unavailable' => 'Crypto payments are not available right now. Try again later.',
        ];
        $cripayError = $cripayErrors[$cripayResult['error']] ?? $cripayErrors['unavailable'];
    }
}

if (!$cripaySettings['ready'] || !$cripaySettings['packages']) {
    message('info', 'Crypto payments are not available right now.');
    if (function_exists('canAccessAdminCP') && canAccessAdminCP($_SESSION['username'])) {
        message('warning', 'Admin: enable the module and enter the API key, the webhook secret, the credit configuration and at least one package on ' . cripay_webengine_html(__BASE_URL__ . 'admincp/?module=cripay') . '.');
    }

    return;
}

if ($cripayError !== '') {
    message('error', cripay_webengine_html($cripayError));
}

$cripayStatuses = [
    'open' => 'Waiting for your payment.',
    'pending' => 'A transfer arrived. The credits are added when the full payment is confirmed.',
    'paid' => 'Paid. The credits were added to your account.',
    'failed' => 'Not paid. You can buy the package again.',
];

$cripayOrderId = is_string($_GET['order'] ?? null) && preg_match('/^[1-9]\d{0,9}$/D', $_GET['order']) === 1 ? (int) $_GET['order'] : 0;
$cripayOrder = $cripayOrderId ? $cripayStore->order($cripayOrderId) : null;
if ($cripayOrder && $cripayOrder['account_id'] === $cripayAccount['account_id']) {
    echo '<div class="alert alert-' . ($cripayOrder['status'] === 'paid' ? 'success' : 'info') . '" id="cripay-order" data-status="' . cripay_webengine_html($cripayOrder['status']) . '">';
    echo '<b>Order ' . $cripayOrder['id'] . ': ' . number_format($cripayOrder['credits']) . ' credits for ' . cripay_webengine_html($cripayOrder['amount'] . ' ' . $cripayOrder['currency']) . '</b><br/>';
    echo cripay_webengine_html($cripayStatuses[$cripayOrder['status']] ?? $cripayOrder['status']);
    if (in_array($cripayOrder['status'], ['open', 'pending'], true)) {
        echo ' <a href="' . cripay_webengine_html($cripayPage . 'order/' . $cripayOrder['id'] . '/') . '">Check again</a>';
    }
    echo '</div>';
}

echo '<p>Pick a package. You pay on Cripay\'s checkout with a crypto wallet or an exchange, and the credits are added to your account when the payment is confirmed.</p>';
echo '<table class="table table-striped" id="cripay-packages"><thead><tr><th>Credits</th><th>Price</th><th></th></tr></thead><tbody>';
foreach ($cripaySettings['packages'] as $cripayIndex => $cripayPackage) {
    echo '<tr><td>' . number_format($cripayPackage['credits']) . ' credits</td><td>' . cripay_webengine_html($cripayPackage['amount'] . ' ' . $cripayPackage['currency']) . '</td><td style="text-align:right">';
    echo '<form method="post" action="' . cripay_webengine_html($cripayPage) . '" style="margin:0">';
    echo '<input type="hidden" name="cripay_token" value="' . cripay_webengine_html(cripay_webengine_token()) . '"/>';
    echo '<input type="hidden" name="cripay_package" value="' . $cripayIndex . '"/>';
    echo '<button type="submit" class="btn btn-primary cripay-pay">Pay with crypto</button></form></td></tr>';
}
echo '</tbody></table>';

$cripayOrders = $cripayStore->orders(5, $cripayAccount['account_id']);
if ($cripayOrders) {
    echo '<h4>Your latest crypto orders</h4><table class="table table-striped" id="cripay-orders"><thead><tr><th>Order</th><th>Credits</th><th>Price</th><th>Status</th></tr></thead><tbody>';
    foreach ($cripayOrders as $cripayRow) {
        echo '<tr><td><a href="' . cripay_webengine_html($cripayPage . 'order/' . $cripayRow['id'] . '/') . '">' . $cripayRow['id'] . '</a></td><td>' . number_format($cripayRow['credits']) . '</td><td>' . cripay_webengine_html($cripayRow['amount'] . ' ' . $cripayRow['currency']) . '</td><td>' . cripay_webengine_html(ucfirst($cripayRow['status'])) . '</td></tr>';
    }
    echo '</tbody></table>';
}

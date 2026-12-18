<?php

/**
 * AdminCP → admincp/?module=cripay: the module's settings, the webhook address to paste in the Cripay console, whether
 * the module is ready, and the latest orders with their payment and notes.
 *
 * @license MIT
 */

defined('access') or die('Direct access not allowed!');

require_once __PATH_INCLUDES__ . 'cripay/webengine.php';

echo '<h1 class="page-header">Cripay</h1>';

try {
    $cripay = cripay_webengine();
} catch (\Throwable $cripayException) {
    message('error', 'The module could not reach its tables: ' . cripay_webengine_html($cripayException->getMessage()));

    return;
}
$cripayStore = $cripay['store'];

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['cripay_save'])) {
    if (!cripay_webengine_token_ok()) {
        message('error', 'The form expired. Save again.');
    } else {
        $cripayStore->saveSettings(\Cripay\WebEngine\Config::fromForm($_POST, $cripay['saved']));
        message('success', 'Settings saved.');
    }
    $cripaySaved = $cripayStore->settings();
    $cripay['saved'] = $cripaySaved;
    $cripay['settings'] = \Cripay\WebEngine\Config::read(static function (string $field) use ($cripaySaved) {
        return $cripaySaved[$field] ?? null;
    });
}
$cripaySettings = $cripay['settings'];
$cripayValue = static function (string $field) use ($cripay): string {
    return (string) ($cripay['saved'][$field] ?? \Cripay\WebEngine\Config::DEFAULTS[$field]);
};

$cripayConfigs = [];
$cripayProblems = [];
try {
    $cripayConfigs = $cripayStore->creditConfigs();
} catch (\Throwable $cripayException) {
    $cripayProblems[] = 'WebEngine\'s credit configurations could not be read: ' . $cripayException->getMessage();
}
if (!$cripaySettings['enabled']) {
    $cripayProblems[] = 'The module is off.';
}
if ($cripaySettings['mode'] === '') {
    $cripayProblems[] = 'The API key is missing or is not a Cripay secret key (cpr_test_… or cpr_live_…).';
}
if (!\Cripay\WebEngine\Core\Api::isWebhookSecret($cripaySettings['secret'])) {
    $cripayProblems[] = 'The webhook secret is missing or is not one (whsec_…).';
}
if ($cripaySettings['credit_config'] === 0) {
    $cripayProblems[] = 'No credit configuration is chosen.';
} else {
    $cripayProblem = $cripayStore->configProblem($cripayConfigs[$cripaySettings['credit_config']] ?? null);
    if ($cripayProblem !== '') {
        $cripayProblems[] = 'Credit configuration ' . $cripaySettings['credit_config'] . ': ' . $cripayProblem . '.';
    }
}
if (!$cripaySettings['packages']) {
    $cripayProblems[] = 'There are no credit packages.';
}
foreach ($cripaySettings['invalid'] as $cripayLine) {
    $cripayProblems[] = 'This package line is not "price = credits" and is left out: ' . $cripayLine;
}

echo '<div class="panel panel-default"><div class="panel-body">';
echo '<p><b>Webhook URL</b> (Cripay console → Developers → Webhooks): <code id="cripay-webhook-url">' . cripay_webengine_html(__BASE_URL__ . 'api/cripay.php') . '</code></p>';
echo '<p><b>Player page:</b> <code>' . cripay_webengine_html(__BASE_URL__ . 'donation/cripay/') . '</code> (link it from the navigation menu or the donation page).</p>';
echo '<p><b>Mode:</b> ' . cripay_webengine_html($cripaySettings['mode'] ?: 'none') . '. <b>Site:</b> ' . cripay_webengine_html($cripay['site']) . '.</p>';
if ($cripayProblems) {
    echo '<ul id="cripay-problems">';
    foreach ($cripayProblems as $cripayProblem) {
        echo '<li>' . cripay_webengine_html($cripayProblem) . '</li>';
    }
    echo '</ul>';
} else {
    echo '<p id="cripay-ready" class="text-success">Ready: logged-in players can pay with crypto on the player page.</p>';
}
echo '</div></div>';

$cripayFields = [
    ['api_key', 'API key', 'Your secret key from the Cripay console → Developers: cpr_test_… while you test, cpr_live_… to take real payments. Leave empty to keep the saved one.', 'password'],
    ['webhook_secret', 'Webhook secret', 'The signing secret (whsec_…) of the webhook endpoint you add in the Cripay console → Developers → Webhooks, with the webhook URL above. Leave empty to keep the saved one.', 'password'],
    ['currency', 'Currency', 'The currency of the package prices, as a three-letter code: USD, EUR, BRL…', 'text'],
    ['packages', 'Credit packages', 'One package per line, as "price = credits". For example "5.00 = 500" sells 500 credits for 5.00.', 'textarea'],
    ['accepted_assets', 'Accepted coins', 'Optional, comma-separated, for example "USDT, USDC". Empty accepts every coin your Cripay account accepts.', 'text'],
    ['accepted_chains', 'Accepted networks', 'Optional, comma-separated network ids, for example "tron, polygon". Empty accepts every network your Cripay account accepts.', 'text'],
    ['payment_window', 'Payment window (minutes)', 'How long the player has to send the payment, from 5 to 2880.', 'number'],
    ['api_url', 'API URL', 'Leave empty. Only for testing against another Cripay API.', 'text'],
];

echo '<form action="" method="post" id="cripay-settings"><table class="table table-striped table-bordered table-hover module_config_tables">';
echo '<tr><th>Status<br/><span>Turns the player page on.</span></th><td>';
enabledisableCheckboxes('enabled', $cripaySettings['enabled'] ? 1 : 0, 'Enabled', 'Disabled');
echo '</td></tr>';
echo '<tr><th>Credit configuration<br/><span>Where the credits go: one of Credits → Credit Configurations. It must name the account (user id, username or email), not a character.</span></th><td><select name="credit_config" class="form-control"><option value="0">Choose one</option>';
foreach ($cripayConfigs as $cripayId => $cripayConfig) {
    echo '<option value="' . (int) $cripayId . '"' . ($cripayId === $cripaySettings['credit_config'] ? ' selected' : '') . '>' . cripay_webengine_html($cripayConfig['config_title'] . ' (' . $cripayConfig['config_table'] . '.' . $cripayConfig['config_credits_col'] . ')') . '</option>';
}
echo '</select></td></tr>';
foreach ($cripayFields as [$cripayField, $cripayLabel, $cripayHelp, $cripayType]) {
    echo '<tr><th>' . cripay_webengine_html($cripayLabel) . '<br/><span>' . cripay_webengine_html($cripayHelp) . '</span></th><td>';
    if ($cripayType === 'textarea') {
        echo '<textarea name="' . $cripayField . '" class="form-control" rows="5">' . cripay_webengine_html($cripayValue($cripayField)) . '</textarea>';
    } elseif ($cripayType === 'password') {
        $cripaySet = $cripayValue($cripayField) !== '';
        echo '<input type="password" name="' . $cripayField . '" class="form-control" autocomplete="off" value="" placeholder="' . ($cripaySet ? 'Saved. Leave empty to keep it.' : '') . '"/>';
    } else {
        echo '<input type="' . $cripayType . '" name="' . $cripayField . '" class="form-control" value="' . cripay_webengine_html($cripayValue($cripayField)) . '"/>';
    }
    echo '</td></tr>';
}
echo '<tr><td colspan="2"><input type="hidden" name="cripay_token" value="' . cripay_webengine_html(cripay_webengine_token()) . '"/><input type="submit" name="cripay_save" value="Save Changes" class="btn btn-success"/></td></tr>';
echo '</table></form>';

echo '<h3>Orders</h3><div class="table-responsive"><table class="table table-striped" id="cripay-admin-orders" style="table-layout:fixed;width:100%"><colgroup><col style="width:6%"/><col style="width:10%"/><col style="width:7%"/><col style="width:9%"/><col style="width:7%"/><col style="width:14%"/><col style="width:35%"/><col style="width:12%"/></colgroup><thead><tr><th>Order</th><th>Account</th><th>Credits</th><th>Price</th><th>Status</th><th>Cripay payment</th><th>Note</th><th>Updated</th></tr></thead><tbody>';
foreach ($cripayStore->orders(100) as $cripayRow) {
    echo '<tr><td>' . $cripayRow['id'] . '</td><td>' . cripay_webengine_html($cripayRow['username']) . ' (' . $cripayRow['account_id'] . ')</td><td>' . $cripayRow['credits'] . '</td><td>' . cripay_webengine_html($cripayRow['amount'] . ' ' . $cripayRow['currency']) . '</td><td>' . cripay_webengine_html($cripayRow['status']) . '</td><td style="overflow-wrap:anywhere">' . cripay_webengine_html($cripayRow['payment_id']) . '</td><td style="overflow-wrap:anywhere">' . cripay_webengine_html($cripayRow['note']) . '</td><td>' . gmdate('Y-m-d H:i', $cripayRow['updated_at']) . ' UTC</td></tr>';
}
echo '</tbody></table></div>';

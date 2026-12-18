<?php

/**
 * Opening the Cripay payment for a credits package, when a logged-in player presses its button on /donation/cripay/.
 *
 * @license MIT
 */

namespace Cripay\WebEngine;

use Cripay\WebEngine\Core\Api;
use Cripay\WebEngine\Core\Checkout;

final class Purchase
{
    /**
     * Opens (or reuses) the payment for the package the player chose.
     *
     * @param array  $settings Config::read().
     * @param Store  $store    The module's and WebEngine's tables.
     * @param array  $player   `account_id` (memb_guid), `username` (memb___id) and `email` of the logged-in account.
     * @param string $package  The posted package number (its position in the settings, from 0).
     * @param array  $urls     `site` (Config::site()), `return` (the order page, with "{order}" for its id), `back`
     *                         (the packages page).
     * @param callable|null $log Receives a line for the server's log when the payment could not be opened.
     * @param Api|null      $api The API client; the settings' key by default.
     * @return array `['ok' => true, 'url' => checkout, 'order' => id]` or `['ok' => false, 'error' => code]`, the code
     *               one of `unavailable`, `package`, `rate_unavailable`, `unsupported_currency`.
     */
    public static function start(array $settings, Store $store, array $player, string $package, array $urls, int $now, ?callable $log = null, ?Api $api = null): array
    {
        if (!$settings['ready']) {
            return ['ok' => false, 'error' => 'unavailable'];
        }
        $index = preg_match('/^\d{1,3}$/D', $package) === 1 ? (int) $package : -1;
        if (!isset($settings['packages'][$index])) {
            return ['ok' => false, 'error' => 'package'];
        }
        $problem = $store->configProblem($store->creditConfig($settings['credit_config']));
        if ($problem !== '') {
            if ($log) {
                $log(sprintf('Cripay: credit configuration %d cannot take credits: %s. Pick another one on admincp/?module=cripay.', $settings['credit_config'], $problem));
            }

            return ['ok' => false, 'error' => 'unavailable'];
        }
        $chosen = $settings['packages'][$index];
        $order = $store->orderFor(
            ['account_id' => (int) $player['account_id'], 'username' => (string) $player['username']],
            $chosen,
            $settings['credit_config'],
            $urls['site'],
            $settings['window'],
            $now
        );
        $return = str_replace('{order}', (string) $order['id'], $urls['return']);
        $email = (string) ($player['email'] ?? '');

        $result = Checkout::start(
            $api ?? Config::api($settings),
            $settings['mode'],
            [
                'panel' => Config::PANEL,
                'site' => $order['site'],
                'invoice_id' => (string) $order['id'],
                'client_id' => (string) $order['account_id'],
                'merchant_order_id' => Config::PANEL . '-' . $order['id'],
                'amount' => $order['amount'],
                'currency' => $order['currency'],
                'description' => sprintf('%d credits', $order['credits']),
                'success_url' => $return,
                'cancel_url' => $urls['back'],
                'customer_email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
                'metadata' => ['credits' => (string) $order['credits']],
            ],
            [
                'accepted_assets' => $settings['assets'],
                'accepted_chains' => $settings['chains'],
                'expires_in_minutes' => $settings['window'],
                'plugin_version' => Config::VERSION,
            ],
            $now
        );
        if (!$result['ok']) {
            if ($log) {
                $log(sprintf('Cripay: could not open a payment of %s %s for order %d: %s', $order['amount'], $order['currency'], $order['id'], self::hint($result['error'])));
            }
            $known = ['rate_unavailable', 'unsupported_currency'];

            return ['ok' => false, 'error' => in_array($result['error'], $known, true) ? $result['error'] : 'unavailable'];
        }
        $store->opened($order['id'], (string) $result['payment']['id'], $now);

        return ['ok' => true, 'url' => (string) $result['checkout_url'], 'order' => $order['id']];
    }

    /** What the server owner should do about an API error, for the log. */
    public static function hint(string $code): string
    {
        switch ($code) {
            case 'fee_credit_exhausted':
            case 'fee_credit_insufficient':
                return $code . ': top up your fee credit in the Cripay console';
            case 'no_payout_address':
            case 'evm_network_unavailable':
                return $code . ': add a payout wallet in the Cripay console (Settings → Payout wallets)';
            case 'network_unavailable':
                return $code . ': every network you accept is paused right now; accept another one';
            case 'unsupported_currency':
                return $code . ': Cripay does not price payments in this currency; pick another one in the Cripay settings';
            case 'invalid_api_key':
            case 'unauthorized':
            case 'forbidden':
                return $code . ': the API key was rejected; paste a valid one in the Cripay settings';
            case 'api_unreachable':
                return 'the Cripay API could not be reached';
        }

        return $code;
    }
}

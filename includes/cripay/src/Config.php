<?php

/**
 * The module's settings (AdminCP → admincp/?module=cripay), read and checked.
 *
 * @license MIT
 */

namespace Cripay\WebEngine;

use Cripay\WebEngine\Core\Api;
use Cripay\WebEngine\Core\Checkout;
use Cripay\WebEngine\Core\Money;

final class Config
{
    public const PANEL = 'webengine';
    public const VERSION = '1.0.0';

    /** The most credits one package may add. */
    public const MAX_CREDITS = 10000000;

    /** The settings the admin page saves, with their defaults. */
    public const DEFAULTS = [
        'enabled' => '0',
        'api_key' => '',
        'webhook_secret' => '',
        'currency' => 'USD',
        'packages' => "5.00 = 500\n10.00 = 1100\n25.00 = 3000",
        'credit_config' => '0',
        'accepted_assets' => '',
        'accepted_chains' => '',
        'payment_window' => '60',
        'api_url' => '',
    ];

    /**
     * Reads the settings.
     *
     * @param callable $setting Returns a setting's saved value by its name, or null when it was never saved.
     * @return array{enabled: bool, key: string, secret: string, mode: string, currency: string, packages: array,
     *               invalid: array, credit_config: int, assets: array, chains: array, window: int, api_url: string,
     *               ready: bool}
     */
    public static function read(callable $setting): array
    {
        $text = static function (string $field) use ($setting): string {
            $value = $setting($field);
            if ($value === null) {
                $value = self::DEFAULTS[$field];
            }

            return is_scalar($value) ? trim((string) $value) : '';
        };
        $key = $text('api_key');
        $secret = $text('webhook_secret');
        $currency = strtoupper($text('currency'));
        $currency = preg_match('/^[A-Z]{3}$/D', $currency) === 1 ? $currency : 'USD';
        [$packages, $invalid] = self::packages($text('packages'), $currency);
        $enabled = $text('enabled') === '1';
        $mode = Api::keyMode($key);
        $creditConfig = preg_match('/^[1-9]\d{0,9}$/D', $text('credit_config')) === 1 ? (int) $text('credit_config') : 0;

        return [
            'enabled' => $enabled,
            'key' => $key,
            'secret' => $secret,
            'mode' => $mode,
            'currency' => $currency,
            'packages' => $packages,
            'invalid' => $invalid,
            'credit_config' => $creditConfig,
            'assets' => Checkout::listSetting($text('accepted_assets'), true),
            'chains' => Checkout::listSetting($text('accepted_chains'), false),
            'window' => Checkout::window($text('payment_window')),
            'api_url' => $text('api_url'),
            'ready' => $enabled && $mode !== '' && Api::isWebhookSecret($secret) && $creditConfig > 0,
        ];
    }

    /**
     * The credit packages, one per line as "<price> = <credits>", for example "5.00 = 500".
     *
     * @return array{0: array, 1: array} The packages (`amount`, `credits`, `currency`), in the order written, and the
     *                                   lines that are not a package.
     */
    public static function packages(string $lines, string $currency): array
    {
        $packages = [];
        $invalid = [];
        foreach (preg_split('/\R/', $lines) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/^(\d{1,9}(?:\.\d{1,2})?)\s*=\s*(\d{1,9})$/D', $line, $m) !== 1) {
                $invalid[] = $line;
                continue;
            }
            $amount = Money::normalize($m[1]);
            $credits = (int) $m[2];
            if ($amount === null || Money::compare($amount, '0') !== 1 || $credits < 1 || $credits > self::MAX_CREDITS) {
                $invalid[] = $line;
                continue;
            }
            $packages[] = ['amount' => number_format((float) $amount, 2, '.', ''), 'credits' => $credits, 'currency' => $currency];
        }

        return [$packages, $invalid];
    }

    /**
     * The values a submitted settings form saves: the known fields only, trimmed. An empty API key or webhook secret
     * keeps the saved one, so the form never has to show a secret.
     *
     * @param array $posted The form fields ($_POST).
     * @param array $saved  The values saved before (name => value).
     */
    public static function fromForm(array $posted, array $saved): array
    {
        $values = [];
        foreach (array_keys(self::DEFAULTS) as $field) {
            $value = $posted[$field] ?? '';
            $value = is_string($value) ? trim(str_replace("\r\n", "\n", $value)) : '';
            if (in_array($field, ['api_key', 'webhook_secret'], true) && $value === '') {
                $value = (string) ($saved[$field] ?? '');
            }
            if ($field === 'enabled') {
                $value = $value === '1' ? '1' : '0';
            }
            $values[$field] = substr($value, 0, 4000);
        }

        return $values;
    }

    /**
     * This installation, as written in the payments it opens: the host (and port and path) of the site's address.
     *
     * @param string $baseUrl WebEngine's __BASE_URL__.
     */
    public static function site(string $baseUrl): string
    {
        $parts = parse_url($baseUrl);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return 'webengine';
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        return $host . $port . $path;
    }

    /** The API client for the settings' key. */
    public static function api(array $settings): Api
    {
        return new Api($settings['key'], $settings['api_url'], 'Cripay-WebEngine/' . self::VERSION . ' PHP/' . PHP_VERSION);
    }
}

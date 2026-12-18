<?php

/**
 * The module inside a running WebEngine: its connection to the MU database, its settings, this site's address and its
 * log. Included by modules/donation/cripay.php, api/cripay.php and admincp/modules/cripay.php after WebEngine has
 * loaded (includes/webengine.php), so WebEngine's settings and its server files' table names are defined.
 *
 * @license MIT
 */

defined('access') or die('Direct access not allowed!');

require_once __DIR__ . '/bootstrap.php';

if (!function_exists('cripay_webengine')) {
    /**
     * The module's settings and tables, and this installation's site.
     *
     * The connection uses WebEngine's database settings and the same PDO driver, to the database WebEngine keeps its
     * own tables in (the second database when WebEngine uses two). A credit configuration on the other database is
     * reached by its full name on the same server, so adding credits stays one transaction.
     *
     * @return array{settings: array, saved: array, store: \Cripay\WebEngine\Store, site: string}
     */
    function cripay_webengine(): array
    {
        static $cripay = null;
        if ($cripay !== null) {
            return $cripay;
        }
        $config = webengineConfigs();
        $main = (string) $config['SQL_DB_NAME'];
        $second = !empty($config['SQL_USE_2_DB']) ? (string) $config['SQL_DB_2_NAME'] : $main;
        $host = (string) $config['SQL_DB_HOST'];
        $port = (string) $config['SQL_DB_PORT'];
        $dsn = (string) $config['SQL_PDO_DRIVER'] === '2'
            ? 'sqlsrv:Server=' . $host . ',' . $port . ';Database=' . $second
            : 'dblib:host=' . $host . ':' . $port . ';dbname=' . $second;
        $db = new PDO($dsn, (string) $config['SQL_DB_USER'], (string) $config['SQL_DB_PASS']);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $store = new \Cripay\WebEngine\Store($db, [
            'accounts' => _TBL_MI_,
            'account_id' => _CLMN_MEMBID_,
            'account_username' => _CLMN_USERNM_,
            'account_email' => _CLMN_EMAIL_,
            'status' => _TBL_MS_,
            'status_username' => _CLMN_MS_MEMBID_,
            'status_online' => _CLMN_CONNSTAT_,
            'credit_configs' => WEBENGINE_CREDITS_CONFIG,
            'credit_logs' => WEBENGINE_CREDITS_LOGS,
        ], ['MuOnline' => $main, 'Me_MuOnline' => $second], WE_PREFIX);
        if (!$store->installed()) {
            $store->install();
        }
        $saved = $store->settings();
        $cripay = [
            'settings' => \Cripay\WebEngine\Config::read(static function (string $field) use ($saved) {
                return $saved[$field] ?? null;
            }),
            'saved' => $saved,
            'store' => $store,
            'site' => \Cripay\WebEngine\Config::site(__BASE_URL__),
        ];

        return $cripay;
    }

    /** Writes a line to WebEngine's includes/logs/cripay.log. */
    function cripay_webengine_log(string $line): void
    {
        @error_log(gmdate('Y-m-d H:i:s') . ' UTC ' . $line . "\n", 3, __PATH_INCLUDES__ . 'logs/cripay.log');
    }

    /** Escapes a value for HTML. */
    function cripay_webengine_html($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /** The form token of this session, for the module's forms. */
    function cripay_webengine_token(): string
    {
        if (empty($_SESSION['cripay_token']) || !is_string($_SESSION['cripay_token'])) {
            $_SESSION['cripay_token'] = bin2hex(random_bytes(16));
        }

        return $_SESSION['cripay_token'];
    }

    /** True when a posted form carries this session's token. */
    function cripay_webengine_token_ok(): bool
    {
        $posted = $_POST['cripay_token'] ?? '';

        return is_string($posted) && !empty($_SESSION['cripay_token']) && hash_equals((string) $_SESSION['cripay_token'], $posted);
    }
}

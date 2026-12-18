<?php

/**
 * The module's tables (one row per credits order, one per credited payment, one per handled event, and the settings)
 * and the WebEngine tables it reads and writes: the credit configurations, the accounts, the online status, the
 * credits table of the chosen configuration and WebEngine's credits log.
 *
 * Credits are what make a payment add credits once. The row is keyed by the Cripay payment id and written in the same
 * transaction that marks the order paid, adds the credits and writes WebEngine's credits log, so a redelivered or
 * concurrent webhook for the same payment finds the row (or waits for it) and adds nothing.
 *
 * The SQL runs on Microsoft SQL Server (the MU database WebEngine uses, through pdo_dblib or pdo_sqlsrv) and on
 * SQLite (the unit tests). Square brackets quote names on both.
 *
 * @license MIT
 */

namespace Cripay\WebEngine;

final class Store
{
    /** The ways a credit configuration can name its user (config_user_col_id); "character" is not supported. */
    public const IDENTIFIERS = ['userid', 'username', 'email'];

    /** WebEngine's table and column names, as its igcn.tables.php defines them. */
    public const NAMES = [
        'accounts' => 'MEMB_INFO',
        'account_id' => 'memb_guid',
        'account_username' => 'memb___id',
        'account_email' => 'mail_addr',
        'status' => 'MEMB_STAT',
        'status_username' => 'memb___id',
        'status_online' => 'ConnectStat',
        'credit_configs' => 'WEBENGINE_CREDITS_CONFIG',
        'credit_logs' => 'WEBENGINE_CREDITS_LOGS',
    ];

    /** @var \PDO */
    private $db;

    /** @var array */
    private $names;

    /** @var array<string, string> WebEngine's database names: "MuOnline" and "Me_MuOnline" => the real name. */
    private $databases;

    /** @var string */
    private $prefix;

    /** @var bool */
    private $sqlite;

    /**
     * @param \PDO   $db        A connection to the database WebEngine keeps its own tables in.
     * @param array  $names     NAMES, with this site's server files' names.
     * @param array  $databases "MuOnline" and "Me_MuOnline" => the database's real name (SQL Server only).
     * @param string $prefix    WebEngine's table prefix (WE_PREFIX).
     */
    public function __construct(\PDO $db, array $names = [], array $databases = [], string $prefix = '')
    {
        $this->db = $db;
        $this->names = array_merge(self::NAMES, $names);
        foreach ($this->names as $key => $name) {
            if (!self::isName($name)) {
                throw new \InvalidArgumentException('Not a table or column name: ' . $key);
            }
        }
        foreach ($databases as $name) {
            if (!self::isName($name)) {
                throw new \InvalidArgumentException('Not a database name: ' . $name);
            }
        }
        if ($prefix !== '' && !self::isName($prefix)) {
            throw new \InvalidArgumentException('Not a table prefix: ' . $prefix);
        }
        $this->databases = $databases;
        $this->prefix = $prefix;
        $this->sqlite = $db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    /** True for a plain table, column or database name: letters, digits and underscores. */
    public static function isName($name): bool
    {
        return is_string($name) && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $name) === 1;
    }

    /** The CREATE TABLE statements, for SQL Server or SQLite. */
    public function schema(): array
    {
        $id = $this->sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT IDENTITY(1,1) NOT NULL PRIMARY KEY';
        $tables = [
            'CRIPAY_ORDERS' => "[id] {$id},
                [account_id] INT NOT NULL,
                [username] VARCHAR(64) NOT NULL,
                [config_id] INT NOT NULL,
                [credits] INT NOT NULL,
                [amount] VARCHAR(32) NOT NULL,
                [currency] VARCHAR(8) NOT NULL,
                [site] VARCHAR(255) NOT NULL,
                [status] VARCHAR(16) NOT NULL DEFAULT 'open',
                [payment_id] VARCHAR(64) NOT NULL DEFAULT '',
                [note] VARCHAR(2000) NOT NULL DEFAULT '',
                [created_at] INT NOT NULL,
                [updated_at] INT NOT NULL",
            'CRIPAY_CREDITS' => "[payment_id] VARCHAR(64) NOT NULL PRIMARY KEY,
                [order_id] INT NOT NULL,
                [account_id] INT NOT NULL,
                [credits] INT NOT NULL,
                [config_id] INT NOT NULL,
                [credit_table] VARCHAR(200) NOT NULL,
                [identifier] VARCHAR(255) NOT NULL,
                [amount] VARCHAR(32) NOT NULL,
                [currency] VARCHAR(8) NOT NULL,
                [mode] VARCHAR(8) NOT NULL,
                [created_at] INT NOT NULL",
            'CRIPAY_EVENTS' => "[event_id] VARCHAR(64) NOT NULL PRIMARY KEY,
                [type] VARCHAR(32) NOT NULL,
                [payment_id] VARCHAR(64) NOT NULL DEFAULT '',
                [order_id] INT NOT NULL DEFAULT 0,
                [decision] VARCHAR(32) NOT NULL,
                [created_at] INT NOT NULL",
            'CRIPAY_SETTINGS' => "[name] VARCHAR(64) NOT NULL PRIMARY KEY,
                [value] VARCHAR(4000) NOT NULL DEFAULT ''",
        ];
        $statements = [];
        foreach ($tables as $name => $columns) {
            $table = $this->prefix . $name;
            $statements[] = $this->sqlite
                ? "CREATE TABLE IF NOT EXISTS [{$table}] ({$columns})"
                : "IF OBJECT_ID(N'[dbo].[{$table}]', N'U') IS NULL CREATE TABLE [dbo].[{$table}] ({$columns})";
        }

        return $statements;
    }

    /** Creates the tables when they are missing. */
    public function install(): void
    {
        foreach ($this->schema() as $sql) {
            $this->db->exec($sql);
        }
    }

    /** True when the module's tables exist. */
    public function installed(): bool
    {
        try {
            $this->run('SELECT COUNT(*) FROM ' . $this->own('CRIPAY_SETTINGS'), [])->fetchColumn();

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // --- Settings -----------------------------------------------------------------------------------------------

    /** The saved settings, name => value. */
    public function settings(): array
    {
        $values = [];
        foreach ($this->run('SELECT [name], [value] FROM ' . $this->own('CRIPAY_SETTINGS'), [])->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $values[(string) $row['name']] = (string) $row['value'];
        }

        return $values;
    }

    /** Saves settings (name => value), in one transaction. */
    public function saveSettings(array $values): void
    {
        $table = $this->own('CRIPAY_SETTINGS');
        $this->db->beginTransaction();
        try {
            foreach ($values as $name => $value) {
                $updated = $this->run("UPDATE {$table} SET [value] = ? WHERE [name] = ?", [(string) $value, (string) $name])->rowCount();
                if ($updated === 0) {
                    $this->run("INSERT INTO {$table} ([name], [value]) VALUES (?, ?)", [(string) $name, (string) $value]);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    // --- WebEngine's tables -------------------------------------------------------------------------------------

    /** WebEngine's credit configurations (Credits → Credit Configurations), by id. */
    public function creditConfigs(): array
    {
        $rows = $this->run('SELECT * FROM ' . $this->own($this->names['credit_configs'], false) . ' ORDER BY [config_id] ASC', [])->fetchAll(\PDO::FETCH_ASSOC);
        $configs = [];
        foreach ($rows as $row) {
            $configs[(int) $row['config_id']] = $row;
        }

        return $configs;
    }

    /** One credit configuration, or null. */
    public function creditConfig(int $id): ?array
    {
        $row = $this->run('SELECT * FROM ' . $this->own($this->names['credit_configs'], false) . ' WHERE [config_id] = ?', [$id])->fetch(\PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Why a credit configuration cannot take credits from this module, or '' when it can.
     */
    public function configProblem(?array $config): string
    {
        if ($config === null) {
            return 'the credit configuration does not exist';
        }
        if (!in_array((string) $config['config_user_col_id'], self::IDENTIFIERS, true)) {
            return 'credit configurations that name a character are not supported; pick one that names the account (user id, username or email)';
        }
        foreach (['config_table', 'config_credits_col', 'config_user_col'] as $field) {
            if (!self::isName($config[$field] ?? null)) {
                return 'the configuration\'s ' . $field . ' is not a plain table or column name';
            }
        }
        if (!$this->sqlite && !isset($this->databases[(string) $config['config_database']])) {
            return 'the configuration\'s database is neither MuOnline nor Me_MuOnline';
        }

        return '';
    }

    /**
     * The value that names the account in a credit configuration's table: its id, username or email.
     *
     * @param array $order An order (account_id, username).
     */
    public function identifier(array $config, array $order): string
    {
        switch ((string) $config['config_user_col_id']) {
            case 'userid':
                return (string) $order['account_id'];
            case 'username':
                return (string) $order['username'];
            case 'email':
                $n = $this->names;
                $email = $this->run("SELECT [{$n['account_email']}] FROM " . $this->own($n['accounts'], false) . " WHERE [{$n['account_id']}] = ?", [$order['account_id']])->fetchColumn();
                if (!is_string($email) || $email === '') {
                    throw new \RuntimeException(sprintf('account %d has no email', $order['account_id']));
                }

                return $email;
        }
        throw new \InvalidArgumentException('Unsupported credit configuration identifier.');
    }

    /** True when the game server reports the account online (MEMB_STAT). */
    public function online(string $username): bool
    {
        $n = $this->names;

        return (bool) $this->run(
            "SELECT 1 FROM " . $this->own($n['status'], false) . " WHERE [{$n['status_username']}] = ? AND [{$n['status_online']}] = 1",
            [$username]
        )->fetchColumn();
    }

    /** An account's email (MEMB_INFO), or ''. */
    public function accountEmail(int $accountId): string
    {
        $n = $this->names;
        $email = $this->run("SELECT [{$n['account_email']}] FROM " . $this->own($n['accounts'], false) . " WHERE [{$n['account_id']}] = ?", [$accountId])->fetchColumn();

        return is_string($email) ? trim($email) : '';
    }

    // --- Orders -------------------------------------------------------------------------------------------------

    /**
     * The order to pay a package with: the account's unpaid order for the same package, opened within the payment
     * window, or a new one. Reusing it lets Cripay hand back the payment already open for it, so pressing the button
     * twice never opens two payments.
     *
     * @param array $account  `account_id` (memb_guid) and `username` (memb___id).
     * @param array $package  `amount` (decimal string), `credits` (int) and `currency`.
     */
    public function orderFor(array $account, array $package, int $configId, string $site, int $windowMinutes, int $now): array
    {
        $table = $this->own('CRIPAY_ORDERS');
        $rows = $this->run(
            $this->top("SELECT {top} * FROM {$table} WHERE [account_id] = ? AND [credits] = ? AND [amount] = ? AND [currency] = ? AND [config_id] = ? AND [site] = ? AND [status] IN ('open', 'pending') AND [created_at] >= ? ORDER BY [id] DESC {limit}", 1),
            [(int) $account['account_id'], $package['credits'], $package['amount'], $package['currency'], $configId, $site, $now - $windowMinutes * 60]
        )->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows) {
            return self::row($rows[0]);
        }
        $values = [(int) $account['account_id'], substr((string) $account['username'], 0, 64), $configId, $package['credits'], $package['amount'], $package['currency'], substr($site, 0, 255), $now, $now];
        $columns = '([account_id], [username], [config_id], [credits], [amount], [currency], [site], [status], [payment_id], [note], [created_at], [updated_at])';
        if ($this->sqlite) {
            $this->run("INSERT INTO {$table} {$columns} VALUES (?, ?, ?, ?, ?, ?, ?, 'open', '', '', ?, ?)", $values);
            $id = (int) $this->db->lastInsertId();
        } else {
            $id = (int) $this->run("INSERT INTO {$table} {$columns} OUTPUT INSERTED.[id] VALUES (?, ?, ?, ?, ?, ?, ?, 'open', '', '', ?, ?)", $values)->fetchColumn();
        }

        return $this->order($id);
    }

    /** One order, or null. */
    public function order(int $id): ?array
    {
        $row = $this->run('SELECT * FROM ' . $this->own('CRIPAY_ORDERS') . ' WHERE [id] = ?', [$id])->fetch(\PDO::FETCH_ASSOC);

        return $row ? self::row($row) : null;
    }

    /** The latest orders, newest first, optionally of one account. */
    public function orders(int $limit, int $accountId = 0): array
    {
        $limit = max(1, min(500, $limit));
        $table = $this->own('CRIPAY_ORDERS');
        $rows = $accountId > 0
            ? $this->run($this->top("SELECT {top} * FROM {$table} WHERE [account_id] = ? ORDER BY [id] DESC {limit}", $limit), [$accountId])
            : $this->run($this->top("SELECT {top} * FROM {$table} ORDER BY [id] DESC {limit}", $limit), []);

        return array_map([self::class, 'row'], $rows->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** The credit of a payment, or null when it added no credits. */
    public function credit(string $paymentId): ?array
    {
        $row = $this->run('SELECT * FROM ' . $this->own('CRIPAY_CREDITS') . ' WHERE [payment_id] = ?', [$paymentId])->fetch(\PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** True when this event id was handled before. */
    public function seen(string $eventId): bool
    {
        return (bool) $this->run('SELECT 1 FROM ' . $this->own('CRIPAY_EVENTS') . ' WHERE [event_id] = ?', [$eventId])->fetchColumn();
    }

    /** Remembers a handled event; a second delivery of it changes nothing. */
    public function remember(array $event, int $orderId, string $decision, int $now): void
    {
        $this->insertOnce(
            'INSERT INTO ' . $this->own('CRIPAY_EVENTS') . ' ([event_id], [type], [payment_id], [order_id], [decision], [created_at]) VALUES (?, ?, ?, ?, ?, ?)',
            [substr($event['event_id'], 0, 64), substr($event['type'], 0, 32), substr($event['payment_id'], 0, 64), $orderId, substr($decision, 0, 32), $now]
        );
    }

    /** Links the payment opened for an order to it. */
    public function opened(int $orderId, string $paymentId, int $now): void
    {
        $this->run(
            'UPDATE ' . $this->own('CRIPAY_ORDERS') . " SET [payment_id] = ?, [updated_at] = ? WHERE [id] = ? AND [status] IN ('open', 'pending')",
            [$paymentId, $now, $orderId]
        );
    }

    /**
     * Sets an unpaid order's status (pending or failed) and its note. A paid order never changes back.
     *
     * @param string|null $status Null to change only the note.
     */
    public function mark(int $orderId, ?string $status, string $paymentId, string $note, int $now): void
    {
        $note = substr($note, 0, 2000);
        if ($status === null) {
            $this->run('UPDATE ' . $this->own('CRIPAY_ORDERS') . ' SET [note] = ?, [updated_at] = ? WHERE [id] = ?', [$note, $now, $orderId]);

            return;
        }
        $this->run(
            'UPDATE ' . $this->own('CRIPAY_ORDERS') . " SET [status] = ?, [payment_id] = ?, [note] = ?, [updated_at] = ? WHERE [id] = ? AND [status] <> 'paid'",
            [$status, $paymentId, $note, $now, $orderId]
        );
    }

    /**
     * Adds an order's credits for a payment, once: in one transaction it writes the payment's credit, marks the order
     * paid, adds the credits to the configuration's table and writes WebEngine's credits log.
     *
     * @param array  $config     The order's credit configuration (creditConfig()), checked with configProblem().
     * @param string $identifier identifier() of the order's account in that configuration.
     * @return string `credited`, `duplicate` (this payment already added its credits) or `already_paid` (the order
     *                was paid by another payment; nothing was added).
     */
    public function addCredits(array $order, array $payment, array $config, string $identifier, string $mode, string $note, int $now): string
    {
        $problem = $this->configProblem($config);
        if ($problem !== '') {
            throw new \InvalidArgumentException('Credit configuration ' . (int) ($config['config_id'] ?? 0) . ': ' . $problem);
        }
        $target = $this->creditTable($config);
        $column = (string) $config['config_credits_col'];
        $user = (string) $config['config_user_col'];
        $paymentId = (string) $payment['id'];
        $this->db->beginTransaction();
        try {
            $inserted = $this->insertOnce(
                'INSERT INTO ' . $this->own('CRIPAY_CREDITS') . ' ([payment_id], [order_id], [account_id], [credits], [config_id], [credit_table], [identifier], [amount], [currency], [mode], [created_at]) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$paymentId, $order['id'], $order['account_id'], $order['credits'], (int) $config['config_id'], $target, substr($identifier, 0, 255), (string) ($payment['amount'] ?? ''), (string) ($payment['currency'] ?? ''), $mode, $now]
            );
            if (!$inserted) {
                $this->db->rollBack();

                return 'duplicate';
            }
            $paid = $this->run(
                'UPDATE ' . $this->own('CRIPAY_ORDERS') . " SET [status] = 'paid', [payment_id] = ?, [note] = ?, [updated_at] = ? WHERE [id] = ? AND [status] <> 'paid'",
                [$paymentId, substr($note, 0, 2000), $now, $order['id']]
            )->rowCount();
            if ($paid !== 1) {
                $this->db->rollBack();

                return 'already_paid';
            }
            $added = $this->run(
                "UPDATE {$target} SET [{$column}] = [{$column}] + ? WHERE [{$user}] = ?",
                [$order['credits'], $identifier]
            )->rowCount();
            if ($added !== 1) {
                throw new \RuntimeException(sprintf('%s rows in %s match %s = %s; credits are added to exactly one', $added === 0 ? 'no' : (string) $added, $target, $user, $identifier));
            }
            $this->run(
                'INSERT INTO ' . $this->own($this->names['credit_logs'], false) . ' ([log_config], [log_identifier], [log_credits], [log_transaction], [log_date], [log_inadmincp], [log_module], [log_ip]) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [substr((string) $config['config_title'], 0, 50), substr($identifier, 0, 50), $order['credits'], 'add', (string) $now, 0, 'donation/cripay', 'cripay']
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return 'credited';
    }

    /** The credit configuration's table, with its database on SQL Server. */
    private function creditTable(array $config): string
    {
        $table = (string) $config['config_table'];
        if ($this->sqlite) {
            return "[{$table}]";
        }

        return '[' . $this->databases[(string) $config['config_database']] . "].[dbo].[{$table}]";
    }

    /** A table in the connection's database: the module's own (with WebEngine's prefix) or one of WebEngine's. */
    private function own(string $name, bool $prefixed = true): string
    {
        $table = ($prefixed ? $this->prefix : '') . $name;

        return $this->sqlite ? "[{$table}]" : "[dbo].[{$table}]";
    }

    /** Puts a row limit where each database wants it: "{top}" for SQL Server, "{limit}" for SQLite. */
    private function top(string $sql, int $limit): string
    {
        return str_replace(['{top}', '{limit}'], $this->sqlite ? ['', 'LIMIT ' . $limit] : ['TOP (' . $limit . ')', ''], $sql);
    }

    /** Runs a statement; any database error is thrown, whatever error mode the connection uses. */
    private function run(string $sql, array $params): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        if ($statement === false) {
            throw new \RuntimeException('Database error: ' . implode(' ', (array) $this->db->errorInfo()));
        }
        if ($statement->execute($params) === false) {
            throw new \PDOException('Database error: ' . implode(' ', (array) $statement->errorInfo()), 0);
        }

        return $statement;
    }

    /** Runs an INSERT; false when the row's key already exists. */
    private function insertOnce(string $sql, array $params): bool
    {
        try {
            $statement = $this->db->prepare($sql);
            if ($statement === false) {
                throw new \RuntimeException('Database error: ' . implode(' ', (array) $this->db->errorInfo()));
            }
            if ($statement->execute($params)) {
                return true;
            }
            $error = (array) $statement->errorInfo();
        } catch (\PDOException $e) {
            $error = (array) ($e->errorInfo ?? [$e->getCode()]);
            $error[2] = $error[2] ?? $e->getMessage();
        }
        if (self::duplicate($error)) {
            return false;
        }
        throw new \RuntimeException('Database error: ' . implode(' ', $error));
    }

    /**
     * True when a database error is a duplicate key: SQLSTATE 23000 (SQLite, pdo_sqlsrv), or SQL Server's errors
     * 2627 and 2601, which pdo_dblib reports with SQLSTATE HY000.
     */
    public static function duplicate(array $error): bool
    {
        $state = (string) ($error[0] ?? '');
        $code = (int) ($error[1] ?? 0);
        $message = (string) ($error[2] ?? '');

        return $state === '23000' || in_array($code, [2627, 2601], true) || preg_match('/\b(2627|2601)\b|Violation of PRIMARY KEY|duplicate key/i', $message) === 1;
    }

    /** An order row with typed numbers. */
    private static function row(array $row): array
    {
        foreach (['id', 'account_id', 'config_id', 'credits', 'created_at', 'updated_at'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        foreach (['username', 'amount', 'currency', 'site', 'status', 'payment_id', 'note'] as $key) {
            $row[$key] = trim((string) ($row[$key] ?? ''));
        }

        return $row;
    }
}

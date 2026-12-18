<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * The fake's SQLite database: the orders, their refunds, the payment links and the webhooks with their delivery
 * attempts. The web server and the worker share the file (WAL mode, a busy timeout). Times are stored as Time::iso()
 * text, so they compare as text; amounts in cents.
 */
final class Store
{
    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS orders (
          uuid TEXT PRIMARY KEY,
          access_key TEXT NOT NULL,
          merchant_reference TEXT NOT NULL,
          status TEXT NOT NULL,
          grand_total INTEGER NOT NULL,
          currency TEXT NOT NULL,
          locale TEXT NOT NULL,
          method TEXT NOT NULL,
          method_display TEXT,
          method_options TEXT NOT NULL,
          provider_code TEXT,
          provider_country TEXT,
          intent_uuid TEXT NOT NULL,
          payment_link_uuid TEXT,
          return_url TEXT,
          notification_url TEXT,
          billing TEXT,
          shipping TEXT,
          line_items TEXT,
          expires_at TEXT NOT NULL,
          next_status TEXT,
          next_at TEXT,
          base_url TEXT NOT NULL,
          request TEXT NOT NULL,
          created_at TEXT NOT NULL,
          updated_at TEXT NOT NULL,
          paid_at TEXT
        );
        CREATE INDEX IF NOT EXISTS orders_reference ON orders (access_key, merchant_reference);
        CREATE INDEX IF NOT EXISTS orders_next_at ON orders (next_at);
        CREATE INDEX IF NOT EXISTS orders_expires_at ON orders (status, expires_at);
        CREATE TABLE IF NOT EXISTS refunds (
          uuid TEXT PRIMARY KEY,
          order_uuid TEXT NOT NULL,
          amount INTEGER NOT NULL,
          status TEXT NOT NULL,
          description TEXT,
          type TEXT NOT NULL,
          idempotency_key TEXT NOT NULL,
          next_at TEXT,
          created_at TEXT NOT NULL,
          updated_at TEXT NOT NULL,
          UNIQUE (order_uuid, idempotency_key)
        );
        CREATE TABLE IF NOT EXISTS links (
          uuid TEXT PRIMARY KEY,
          short_id TEXT NOT NULL UNIQUE,
          access_key TEXT NOT NULL,
          description TEXT NOT NULL,
          amount INTEGER NOT NULL,
          currency TEXT NOT NULL,
          locale TEXT NOT NULL,
          type TEXT NOT NULL,
          ask_info INTEGER NOT NULL,
          expires_at TEXT NOT NULL,
          notification_url TEXT,
          return_url TEXT,
          merchant_reference TEXT,
          payment_reference TEXT,
          preferred_provider TEXT,
          preferred_country TEXT,
          base_url TEXT NOT NULL,
          request TEXT NOT NULL,
          created_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS webhooks (
          id INTEGER PRIMARY KEY AUTOINCREMENT,
          order_uuid TEXT NOT NULL,
          refund_uuid TEXT,
          kind TEXT NOT NULL,
          event TEXT NOT NULL,
          url TEXT NOT NULL,
          payload TEXT NOT NULL,
          status TEXT NOT NULL,
          attempts INTEGER NOT NULL DEFAULT 0,
          next_attempt_at TEXT,
          last_status INTEGER,
          last_error TEXT,
          created_at TEXT NOT NULL,
          sent_at TEXT
        );
        CREATE INDEX IF NOT EXISTS webhooks_due ON webhooks (status, next_attempt_at);
        SQL;

    /** The columns each table's update may change */
    private const CHANGEABLE = [
        'orders' => [
            'status', 'merchant_reference', 'grand_total', 'currency', 'locale', 'method', 'method_display', 'method_options',
            'provider_code', 'provider_country', 'intent_uuid', 'return_url', 'notification_url', 'billing', 'shipping',
            'line_items', 'expires_at', 'next_status', 'next_at', 'base_url', 'request', 'updated_at', 'paid_at',
        ],
        'refunds' => ['status', 'description', 'next_at', 'updated_at'],
        'webhooks' => ['status', 'attempts', 'next_attempt_at', 'last_status', 'last_error', 'sent_at'],
    ];

    /** The key column of each table */
    private const KEYS = ['orders' => 'uuid', 'refunds' => 'uuid', 'webhooks' => 'id'];

    /**
     * @param \PDO $db from connect()
     */
    public function __construct(private readonly \PDO $db)
    {
    }

    /**
     * Opens the database file, creating it and its tables when missing. ':memory:' gives a database that lives as
     * long as the connection (the tests).
     *
     * @param string $path
     * @return \PDO
     */
    public static function connect(string $path): \PDO
    {
        if ($path !== ':memory:' && !is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true) && !is_dir(dirname($path))) {
            throw new \RuntimeException('Store::connect: cannot create the folder of ' . $path);
        }
        $db = new \PDO('sqlite:' . $path, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA busy_timeout = 5000');
        if ($path !== ':memory:') {
            $db->exec('PRAGMA journal_mode = WAL');
        }
        $db->exec(self::SCHEMA);

        return $db;
    }

    /**
     * Stores a new row.
     *
     * @param string $table orders, refunds, links or webhooks
     * @param array<string, mixed> $row
     * @return int the new row's id (webhooks)
     */
    public function insert(string $table, array $row): int
    {
        $columns = array_keys($row);
        $this->db->prepare("INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($row);

        return (int)$this->db->lastInsertId();
    }

    /**
     * Changes a row, only while its status is one of $statuses (any status when null), so two requests cannot both
     * finish the same order or refund.
     *
     * @param string $table orders, refunds or webhooks
     * @param string|int $key
     * @param array<string, mixed> $changes column => value
     * @param list<string>|null $statuses
     * @return bool whether the row was changed
     */
    public function update(string $table, string|int $key, array $changes, ?array $statuses = null): bool
    {
        $params = ['key' => $key];
        $set = [];
        foreach ($changes as $column => $value) {
            if (!in_array($column, self::CHANGEABLE[$table] ?? [], true)) {
                throw new \InvalidArgumentException("Store::update: {$table}.{$column} cannot be changed");
            }
            $set[] = "{$column} = :set_{$column}";
            $params['set_' . $column] = $value;
        }
        $sql = "UPDATE {$table} SET " . implode(', ', $set) . ' WHERE ' . self::KEYS[$table] . ' = :key';
        if ($statuses !== null) {
            $sql .= ' AND status IN (' . $this->placeholders('status', $statuses, $params) . ')';
        }
        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return $statement->rowCount() > 0;
    }

    /**
     * An order by its UUID.
     *
     * @param string $uuid
     * @return array<string, mixed>|null
     */
    public function order(string $uuid): ?array
    {
        return $this->one('SELECT * FROM orders WHERE uuid = :uuid', ['uuid' => $uuid]);
    }

    /**
     * The store's order with a merchant reference.
     *
     * @param string $accessKey
     * @param string $reference
     * @return array<string, mixed>|null
     */
    public function orderByReference(string $accessKey, string $reference): ?array
    {
        return $this->one('SELECT * FROM orders WHERE access_key = :key AND merchant_reference = :reference ORDER BY created_at DESC LIMIT 1', ['key' => $accessKey, 'reference' => $reference]);
    }

    /**
     * The newest orders first, optionally only of a merchant reference, a status or a payment link.
     *
     * @param string|null $reference
     * @param string|null $status
     * @param string|null $link a payment link's UUID
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    public function orders(?string $reference, ?string $status, ?string $link, int $limit): array
    {
        $where = [];
        $params = [];
        foreach (['merchant_reference' => $reference, 'status' => $status, 'payment_link_uuid' => $link] as $column => $value) {
            if ($value !== null) {
                $where[] = "{$column} = :{$column}";
                $params[$column] = $value;
            }
        }

        return $this->all('SELECT * FROM orders' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY created_at DESC, rowid DESC LIMIT ' . max(1, $limit), $params);
    }

    /**
     * The orders whose later bank answer is due.
     *
     * @param string $now Time::iso()
     * @return list<array<string, mixed>>
     */
    public function dueOrders(string $now): array
    {
        return $this->all('SELECT * FROM orders WHERE next_at IS NOT NULL AND next_at <= :now ORDER BY next_at', ['now' => $now]);
    }

    /**
     * The orders still waiting for payment whose time is up.
     *
     * @param string $now Time::iso()
     * @return list<array<string, mixed>>
     */
    public function expiredOrders(string $now): array
    {
        return $this->all("SELECT * FROM orders WHERE status = 'PENDING' AND expires_at <= :now ORDER BY expires_at", ['now' => $now]);
    }

    /**
     * A refund by its UUID.
     *
     * @param string $uuid
     * @return array<string, mixed>|null
     */
    public function refund(string $uuid): ?array
    {
        return $this->one('SELECT * FROM refunds WHERE uuid = :uuid', ['uuid' => $uuid]);
    }

    /**
     * An order's refund by its idempotency key.
     *
     * @param string $order
     * @param string $key
     * @return array<string, mixed>|null
     */
    public function refundByKey(string $order, string $key): ?array
    {
        return $this->one('SELECT * FROM refunds WHERE order_uuid = :order AND idempotency_key = :key', ['order' => $order, 'key' => $key]);
    }

    /**
     * An order's refunds, oldest first.
     *
     * @param string $order
     * @return list<array<string, mixed>>
     */
    public function refunds(string $order): array
    {
        return $this->all('SELECT * FROM refunds WHERE order_uuid = :order ORDER BY created_at, rowid', ['order' => $order]);
    }

    /**
     * The refunds waiting whose processing is due.
     *
     * @param string $now Time::iso()
     * @return list<array<string, mixed>>
     */
    public function dueRefunds(string $now): array
    {
        return $this->all("SELECT * FROM refunds WHERE status = 'PENDING' AND next_at IS NOT NULL AND next_at <= :now ORDER BY next_at", ['now' => $now]);
    }

    /**
     * A payment link by its UUID or its short id.
     *
     * @param string $id
     * @return array<string, mixed>|null
     */
    public function link(string $id): ?array
    {
        return $this->one('SELECT * FROM links WHERE uuid = :id OR short_id = :id', ['id' => $id]);
    }

    /**
     * The newest payment links first.
     *
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    public function links(int $limit): array
    {
        return $this->all('SELECT * FROM links ORDER BY created_at DESC, rowid DESC LIMIT ' . max(1, $limit), []);
    }

    /**
     * A webhook by its id.
     *
     * @param int $id
     * @return array<string, mixed>|null
     */
    public function webhook(int $id): ?array
    {
        return $this->one('SELECT * FROM webhooks WHERE id = :id', ['id' => $id]);
    }

    /**
     * Takes a waiting webhook for sending; false when another process took it first.
     *
     * @param int $id
     * @return bool
     */
    public function claimWebhook(int $id): bool
    {
        $statement = $this->db->prepare("UPDATE webhooks SET status = 'sending' WHERE id = :id AND status = 'pending'");
        $statement->execute(['id' => $id]);

        return $statement->rowCount() === 1;
    }

    /**
     * The newest webhooks first, optionally of one order.
     *
     * @param string|null $order
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    public function webhooks(?string $order, int $limit): array
    {
        return $order === null
            ? $this->all('SELECT * FROM webhooks ORDER BY id DESC LIMIT ' . max(1, $limit), [])
            : $this->all('SELECT * FROM webhooks WHERE order_uuid = :order ORDER BY id DESC LIMIT ' . max(1, $limit), ['order' => $order]);
    }

    /**
     * The webhooks waiting whose next try is due, oldest first.
     *
     * @param string $now Time::iso()
     * @return list<array<string, mixed>>
     */
    public function dueWebhooks(string $now): array
    {
        return $this->all("SELECT * FROM webhooks WHERE status = 'pending' AND next_attempt_at <= :now ORDER BY id", ['now' => $now]);
    }

    /**
     * Forgets everything: orders, refunds, payment links and webhooks.
     *
     * @return void
     */
    public function reset(): void
    {
        $this->db->exec('DELETE FROM orders; DELETE FROM refunds; DELETE FROM links; DELETE FROM webhooks;');
    }

    /**
     * Numbered placeholders for an IN list, added to the parameters.
     *
     * @param string $name
     * @param list<string> $values
     * @param array<string, mixed> $params
     * @return string
     */
    private function placeholders(string $name, array $values, array &$params): string
    {
        $names = [];
        foreach ($values as $i => $value) {
            $names[] = ":{$name}_{$i}";
            $params["{$name}_{$i}"] = $value;
        }

        return $names !== [] ? implode(', ', $names) : 'NULL';
    }

    /**
     * @param string $sql
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function one(string $sql, array $params): ?array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @param string $sql
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function all(string $sql, array $params): array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return array_values($statement->fetchAll());
    }
}

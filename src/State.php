<?php

/**
 * Orboni for J2Commerce.
 *
 * @copyright 2026 Orboni
 * @license   GNU General Public License version 2 or later; see LICENSE
 */

namespace Orboni\Plugin\J2commerce\PaymentOrboni;

\defined('_JEXEC') or exit;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

/**
 * What the plugin keeps about an order, in its own table
 * (`#__orboni_j2commerce`, one row per J2Commerce order number): every
 * payment page made for the order (a buyer may still pay an older one), what
 * was applied of each, the webhook events taken, the page that paid the
 * order, the status this plugin left the order in, and the buyer's key back
 * to the store. Not in the order's own `order_params`: J2Commerce writes the
 * whole order row again when the buyer goes back and confirms.
 *
 * Most of it is one JSON column, `data`, read and written whole: what
 * changes it runs under the order's lock ({@see Sync}). The columns the cron
 * reads are written on their own.
 */
class State
{
    public const TABLE = '#__orboni_j2commerce';

    /** What `data` holds. */
    public const DEFAULTS = [
        'token' => '', 'session_id' => '', 'url' => '', 'sessions' => [], 'amount' => 0, 'currency' => '', 'attempt' => 0,
        'states' => [], 'paid_session' => '', 'events' => [], 'finished' => false, 'step' => '', 'left_status' => 0, 'after' => '',
    ];

    /** The table's own columns. */
    public const COLUMNS = ['expires_at', 'checked_at', 'settled_at'];

    /** The order's fields the plugin reads, from `#__j2commerce_orders`. */
    private const ORDER_FIELDS = [
        'j2commerce_order_id', 'order_id', 'order_state_id', 'orderpayment_type', 'order_total', 'order_params',
        'currency_code', 'currency_value', 'user_email', 'user_id', 'token', 'cart_id', 'created_on',
    ];

    /** Whether this request has seen the table as 1.0.2 needs it. */
    private static bool $table = false;

    /**
     * The order's record, or null for an order the plugin never sent to pay.
     *
     * @return array<string, mixed>|null
     */
    public static function get(string $orderId): ?array
    {
        if ($orderId === '') {
            return null;
        }
        $row = self::row($orderId);
        if ($row === null) {
            return null;
        }

        $data = json_decode((string) $row['data'], true);
        $data = \is_array($data) ? $data : [];
        // 1.0.1 kept the last state applied, "id:status:payment_status", as that page's.
        if (! isset($data['states']) && ! empty($data['state'])) {
            $last = explode(':', (string) $data['state'], 2);
            if (\count($last) === 2 && $last[0] !== '') {
                $data['states'] = [$last[0] => $last[1]];
            }
        }

        $record = [];
        foreach (self::DEFAULTS as $key => $default) {
            $value = \array_key_exists($key, $data) ? $data[$key] : $default;
            $record[$key] = match (true) {
                \is_array($default) => (array) $value,
                \is_int($default) => (int) $value,
                \is_bool($default) => (bool) $value,
                default => (string) $value,
            };
        }
        foreach (self::COLUMNS as $column) {
            $record[$column] = (int) $row[$column];
        }

        return $record;
    }

    /**
     * Saves the fields given, and only them: names of {@see DEFAULTS} (kept
     * in `data`, read and written whole: only under the order's lock) and of
     * {@see COLUMNS}. A row is made when there is none.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function save(string $orderId, array $fields): void
    {
        $db = self::db();
        $row = self::row($orderId);
        $data = $row !== null ? json_decode((string) $row['data'], true) : [];
        $data = \is_array($data) ? $data : [];
        unset($data['state']);

        $columns = [];
        $changed = false;
        foreach ($fields as $key => $value) {
            if (\in_array($key, self::COLUMNS, true)) {
                $columns[$key] = (int) $value;
            } elseif (\array_key_exists($key, self::DEFAULTS)) {
                if ($key === 'sessions') {
                    $value = array_values(array_unique(array_map('strval', (array) $value)));
                } elseif ($key === 'events') {
                    $value = array_values((array) $value);
                } elseif ($key === 'states') {
                    $value = (object) (array) $value;
                }
                $data[$key] = $value;
                $changed = true;
            }
        }
        if ($changed || $row === null) {
            // Read back by the cron as unpaid while it has a page and nothing has finished it.
            $columns['open'] = empty($data['finished']) && (string) ($data['paid_session'] ?? '') === '' && (string) ($data['session_id'] ?? '') !== '' ? 1 : 0;
            $columns['data'] = (string) json_encode((object) $data);
        }
        if ($columns === []) {
            return;
        }

        if ($row === null) {
            $columns += ['expires_at' => 0, 'checked_at' => 0, 'settled_at' => 0, 'created_at' => time()];
            $query = $db->getQuery(true)
                ->insert($db->quoteName(self::TABLE))
                ->columns($db->quoteName(array_merge(['order_id'], array_keys($columns))))
                ->values(implode(', ', array_merge([$db->quote($orderId)], array_map(
                    static fn ($name, $value) => $name === 'data' ? $db->quote((string) $value) : (string) (int) $value,
                    array_keys($columns),
                    $columns
                ))));
        } else {
            $query = $db->getQuery(true)
                ->update($db->quoteName(self::TABLE))
                ->where($db->quoteName('order_id').' = '.$db->quote($orderId));
            foreach ($columns as $name => $value) {
                $query->set($db->quoteName($name).' = '.($name === 'data' ? $db->quote((string) $value) : (string) (int) $value));
            }
        }
        $db->setQuery($query)->execute();
    }

    /**
     * What the cron reads back, the longest unread first: orders not paid,
     * until three days after their page closed, every 50 minutes; and paid
     * ones (or ones whose payment left the chain) for two days, every six
     * hours. A new page counts as read 40 minutes before it was made, so its
     * first check comes ten minutes after it.
     *
     * @return list<string>
     */
    public static function due(int $limit): array
    {
        self::table();
        $db = self::db();
        $now = time();
        $query = $db->getQuery(true)
            ->select($db->quoteName('order_id'))
            ->from($db->quoteName(self::TABLE))
            ->where('(('.$db->quoteName('open').' = 1'
                .' AND '.$db->quoteName('expires_at').' > '.($now - Sync::OPEN_SECONDS)
                .' AND '.$db->quoteName('checked_at').' < '.($now - Sync::RECHECK_SECONDS).')'
                .' OR ('.$db->quoteName('settled_at').' > '.($now - Sync::SETTLED_SECONDS)
                .' AND '.$db->quoteName('checked_at').' < '.($now - Sync::SETTLED_RECHECK_SECONDS).'))')
            ->order($db->quoteName('checked_at').' ASC');

        return array_map('strval', (array) $db->setQuery($query, 0, $limit)->loadColumn());
    }

    /**
     * The order as J2Commerce keeps it now.
     *
     * @return array<string, mixed>|null
     */
    public static function order(string $orderId): ?array
    {
        if ($orderId === '') {
            return null;
        }
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName(self::ORDER_FIELDS))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('order_id').' = :order')
            ->bind(':order', $orderId);
        $row = $db->setQuery($query)->loadAssoc();

        return \is_array($row) ? $row : null;
    }

    /**
     * The table as this version needs it: made when it is missing, and the
     * column 1.0.2 added when the update's SQL did not run.
     */
    public static function table(): void
    {
        if (self::$table) {
            return;
        }
        $db = self::db();
        if (! \in_array($db->replacePrefix(self::TABLE), (array) $db->getTableList(), true)) {
            $db->setQuery('CREATE TABLE IF NOT EXISTS '.$db->quoteName(self::TABLE).' ('
                .'`order_id` varchar(255) NOT NULL,'
                .'`data` mediumtext NOT NULL,'
                .'`open` tinyint NOT NULL DEFAULT 1,'
                .'`expires_at` int NOT NULL DEFAULT 0,'
                .'`checked_at` int NOT NULL DEFAULT 0,'
                .'`created_at` int NOT NULL DEFAULT 0,'
                .'`settled_at` int NOT NULL DEFAULT 0,'
                .'PRIMARY KEY (`order_id`),'
                .'KEY `idx_open_checked` (`open`, `checked_at`),'
                .'KEY `idx_settled` (`settled_at`)'
                .') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();
        } elseif (! \array_key_exists('settled_at', $db->getTableColumns(self::TABLE))) {
            $db->setQuery('ALTER TABLE '.$db->quoteName(self::TABLE)
                .' ADD COLUMN `settled_at` int NOT NULL DEFAULT 0, ADD KEY `idx_settled` (`settled_at`)')->execute();
        }
        self::$table = true;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function row(string $orderId): ?array
    {
        self::table();
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName(array_merge(['data'], self::COLUMNS)))
            ->from($db->quoteName(self::TABLE))
            ->where($db->quoteName('order_id').' = :order')
            ->bind(':order', $orderId);
        $row = $db->setQuery($query)->loadAssoc();

        return \is_array($row) ? $row : null;
    }

    private static function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }
}

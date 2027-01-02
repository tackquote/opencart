<?php
/**
 * Which order of this store was placed for which accepted quote: the extension's own table
 * `tackquote_order`, one row per TackQuote reference.
 *
 * It is not kept on the order. OpenCart's own order editor saves through the order API,
 * which builds the order again from a cart and writes `tracking` = '' (4.0.2.3
 * catalog/controller/api/sale/order.php, 4.1.0.4 catalog/controller/api/order.php), so an
 * ordinary edit would drop a reference kept there, and a retry would place a second order
 * and take the stock twice. `editOrder()` keeps the order's id, which is what this holds.
 *
 * The table is made on install and again on first use, because a store that updates the
 * extension's files does not run install(). Uninstalling leaves it: a store that installs
 * the extension again still knows its orders.
 */

namespace Opencart\System\Library\Extension\Tack;

class OrderLedger
{
    public const TABLE = 'tackquote_order';

    private $db;

    /** @param object $db OpenCart's `db` */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /** Make the table when this store does not have it yet. Throws when the database will not. */
    public function ensure(): void
    {
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . self::TABLE . "` ("
            . "`reference` VARCHAR(40) NOT NULL,"
            . " `order_id` INT(11) NOT NULL DEFAULT '0',"
            . " `placed` TINYINT(1) NOT NULL DEFAULT '0',"
            . " `date_added` DATETIME NOT NULL,"
            . " PRIMARY KEY (`reference`),"
            . " KEY `order_id` (`order_id`)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    /**
     * Whether this store can promise one order for one quote: it has the table, and a named
     * lock that is really given. PostgreSQL has neither GET_LOCK() nor these statements.
     */
    public function usable(): bool
    {
        try {
            $this->ensure();
            $name = 'tackquote_check_' . bin2hex(random_bytes(8));
            $got = $this->lock($name, 0);
            if ($got) {
                $this->unlock($name);
            }

            return $got;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return array<int, string> what this store tells TackQuote it can do */
    public function capabilities(): array
    {
        return $this->usable() ? [AgreedOrder::CAPABILITY] : [];
    }

    public function lock(string $name, int $seconds): bool
    {
        $query = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($name) . "', " . $seconds . ") AS `got`");

        return (int) ($query->row['got'] ?? 0) === 1;
    }

    public function unlock(string $name): void
    {
        $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($name) . "') AS `released`");
    }

    /**
     * The order of this reference: null when none was started; else its id, its status
     * (null when the order is not in the store any more) and whether it was finished.
     *
     * A database can give a deleted order's id to a shopper's checkout, and OpenCart keeps every
     * checkout that was not finished as an order without a status. So the id alone is not enough:
     * the order has our reference, or, after an edit has dropped that, it has a status and is as
     * old as the order we kept (keep() holds its own `date_added`, which an edit leaves alone).
     * Version 1.8.0 kept the time it started instead: for those rows the order is from the same
     * minutes and for the buyer of this quote.
     *
     * @param string $email the buyer's, as the quote names it
     *
     * @return array{order_id: int, status: int|null, placed: bool}|null
     */
    public function find(string $reference, string $email): ?array
    {
        $reference = $this->db->escape($reference);
        $query = $this->db->query(
            "SELECT `t`.`order_id`, `t`.`placed`, `o`.`order_status_id` AS `status`"
            . " FROM `" . DB_PREFIX . self::TABLE . "` `t`"
            . " LEFT JOIN `" . DB_PREFIX . "order` `o` ON (`o`.`order_id` = `t`.`order_id` AND (`o`.`tracking` = '" . $reference . "'"
            . " OR (`o`.`order_status_id` > 0 AND (`o`.`date_added` = `t`.`date_added`"
            . " OR (ABS(TIMESTAMPDIFF(SECOND, `t`.`date_added`, `o`.`date_added`)) <= 600"
            . " AND LOWER(`o`.`email`) = LOWER('" . $this->db->escape($email) . "'))))))"
            . " WHERE `t`.`reference` = '" . $reference . "'"
        );
        $row = $query->row;

        // Started, and stopped before the order's id was kept here. Core writes `tracking`
        // in the same statement as the order, so an order that exists can still be found.
        if ($row && (int) $row['order_id'] === 0) {
            $query = $this->db->query(
                "SELECT `order_id`, '0' AS `placed`, `order_status_id` AS `status`"
                . " FROM `" . DB_PREFIX . "order` WHERE `tracking` = '" . $reference . "'"
                . " ORDER BY `order_id` ASC LIMIT 1"
            );
            $row = $query->row;
        }

        return $row ? [
            'order_id' => (int) $row['order_id'],
            'status'   => $row['status'] === null ? null : (int) $row['status'],
            'placed'   => (int) $row['placed'] === 1,
        ] : null;
    }

    /** Before the order is written: this reference is being placed. */
    public function start(string $reference): void
    {
        $this->db->query(
            "REPLACE INTO `" . DB_PREFIX . self::TABLE . "` SET `reference` = '" . $this->db->escape($reference) . "',"
            . " `order_id` = '0', `placed` = '0', `date_added` = NOW()"
        );
    }

    /** The order that was written for it, when that order was made, and whether it is finished. */
    public function keep(string $reference, int $orderId, bool $placed): void
    {
        $this->db->query(
            "UPDATE `" . DB_PREFIX . self::TABLE . "` SET `order_id` = '" . $orderId . "',"
            . " `placed` = '" . ($placed ? 1 : 0) . "',"
            . " `date_added` = COALESCE((SELECT `o`.`date_added` FROM `" . DB_PREFIX . "order` `o`"
            . " WHERE `o`.`order_id` = '" . $orderId . "'), `date_added`)"
            . " WHERE `reference` = '" . $this->db->escape($reference) . "'"
        );
    }
}

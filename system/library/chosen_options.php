<?php
/**
 * What a shopper chose on the product page, kept until the order of the quote is placed: the
 * extension's own table `tackquote_choice`.
 *
 * A quote line names its options to TackQuote as `<option id>:<value id>` pairs, and its order
 * gets the same pairs back. Ticked boxes, a text, a date and a file do not fit in that, so such a
 * choice is kept here and the line names its row: `9999999999:<row>`. No option can have that id,
 * because OpenCart's id columns are INT. Only this store reads it. A shopper's browser cannot name
 * a row: what it sends must be options of the product (OptionGrid::choose()).
 *
 * "Nothing chosen" is kept too, so an order can tell it from a line that does not say.
 */

namespace Opencart\System\Library\Extension\Tack;

class ChosenOptions
{
    public const TABLE = 'tackquote_choice';

    private const MARK = '9999999999:';
    private const MAX_BYTES = 60000;
    /** The store cannot know which quotes are still open, so a choice is kept this long after its last quote. */
    private const KEEP_MONTHS = 24;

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
            . "`choice_id` INT(11) NOT NULL AUTO_INCREMENT,"
            . " `hash` CHAR(64) NOT NULL,"
            . " `product_id` INT(11) NOT NULL,"
            . " `choice` MEDIUMTEXT NOT NULL,"
            . " `date_added` DATETIME NOT NULL,"
            . " PRIMARY KEY (`choice_id`),"
            . " UNIQUE KEY `hash` (`hash`)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    /**
     * Keep a choice; the same one is kept once.
     *
     * @param array{values: array<int, array<int, string>>, texts: array<int, string>, files: array<int, string>} $choice
     *
     * @return string what the quote line names it by, or '' when it could not be kept. The line
     *                then does not say what was chosen, and its order says so.
     */
    public function keep(int $productId, array $choice): string
    {
        try {
            $json = (string) json_encode($choice, JSON_THROW_ON_ERROR);
            if (strlen($json) > self::MAX_BYTES) {
                return '';
            }
            $this->ensure();
            $hash = hash('sha256', $productId . ' ' . $json);
            $find = "SELECT `choice_id` FROM `" . DB_PREFIX . self::TABLE . "` WHERE `hash` = '" . $hash . "'";
            $id = (int) ($this->db->query($find)->row['choice_id'] ?? 0);
            if ($id > 0) {
                $this->db->query("UPDATE `" . DB_PREFIX . self::TABLE . "` SET `date_added` = NOW() WHERE `choice_id` = '" . $id . "'");
            } else {
                $this->db->query(
                    "DELETE FROM `" . DB_PREFIX . self::TABLE . "`"
                    . " WHERE `date_added` < DATE_SUB(NOW(), INTERVAL " . self::KEEP_MONTHS . " MONTH) LIMIT 500"
                );
                $this->db->query(
                    "INSERT IGNORE INTO `" . DB_PREFIX . self::TABLE . "` SET `hash` = '" . $hash . "',"
                    . " `product_id` = '" . $productId . "', `choice` = '" . $this->db->escape($json) . "', `date_added` = NOW()"
                );
                $id = (int) ($this->db->query($find)->row['choice_id'] ?? 0);
            }

            return $id > 0 ? self::MARK . $id : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    public static function isKept(string $option): bool
    {
        return strpos($option, self::MARK) === 0;
    }

    /**
     * @return array{values: array<int, array<int, string>>, texts: array<int, string>, files: array<int, string>}|null
     *         null when it is not here (any more), or was made for another product
     */
    public function find(string $option, int $productId): ?array
    {
        $id = substr($option, strlen(self::MARK));
        if (!self::isKept($option) || !ctype_digit($id)) {
            return null;
        }
        try {
            $query = $this->db->query(
                "SELECT `choice` FROM `" . DB_PREFIX . self::TABLE . "`"
                . " WHERE `choice_id` = '" . (int) $id . "' AND `product_id` = '" . $productId . "'"
            );
        } catch (\Throwable $e) {
            return null;
        }
        $choice = json_decode((string) ($query->row['choice'] ?? ''), true);

        return is_array($choice) ? $choice + ['values' => [], 'texts' => [], 'files' => []] : null;
    }
}

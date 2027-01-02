<?php
/**
 * One handler of a store event, run so that what it throws does not stop an order.
 *
 * OpenCart sends the order email from `checkout/order.addHistory/before`, so before the order gets
 * its status. Its SMTP class throws when the server is down, wants no sign-in or refuses a
 * recipient (4.1.0.4 system/library/mail/smtp.php), and nothing catches that: the order stays
 * without a status, under Missing Orders.
 */

namespace Opencart\System\Library\Extension\Tack;

use Opencart\System\Engine\Action;


class GuardedAction extends Action
{
    private string $handler;
    /** @var callable(string, \Throwable): void */
    private $failed;

    /** @param callable(string, \Throwable): void $failed gets the handler's route and what it threw */
    public function __construct(string $handler, callable $failed)
    {
        parent::__construct($handler);
        $this->handler = $handler;
        $this->failed = $failed;
    }

    /** Whether the event runs when an order gets its status; matched as core does, with `*` and `?`. */
    public static function isForOrder(string $trigger): bool
    {
        $pattern = '/^' . str_replace(['\*', '\?'], ['.*', '.'], preg_quote($trigger, '/')) . '/';

        // 4.0.2.3 and later write a dot before the method, older ones a slash.
        foreach (['.addHistory/before', '.addHistory/after', '/addHistory/before', '/addHistory/after'] as $event) {
            if (preg_match($pattern, 'model/checkout/order' . $event) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Registry             $registry
     * @param array<string, mixed> $args
     */
    public function execute($registry, &$args = []): mixed
    {
        try {
            return parent::execute($registry, $args);
        } catch (\Throwable $e) {
            ($this->failed)($this->handler, $e);

            return null;
        }
    }

    /** Whether the handler sends the buyer the order email (`mail/order`, or one put in its place). */
    public static function isOrderEmail(string $handler): bool
    {
        return preg_match('/mail/i', $handler) === 1 && preg_match('/[.|\/]alert$/i', $handler) !== 1;
    }
}

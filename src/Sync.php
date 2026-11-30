<?php

/**
 * Orboni for J2Commerce.
 *
 * @copyright 2026 Orboni
 * @license   GNU General Public License version 2 or later; see LICENSE
 */

namespace Orboni\Plugin\J2commerce\PaymentOrboni;

\defined('_JEXEC') or exit;

use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHistoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderStatusHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Orboni\Plugin\J2commerce\PaymentOrboni\Extension\PaymentOrboni;

/**
 * The one place an order changes for a payment: the webhook, the buyer's
 * return, the pay button pressed again and the cron all come here. Under the
 * order's lock each payment page is read as Orboni shows it now, and the
 * order follows it, whatever arrives first, twice or out of order.
 *
 * - complete + paid → the "paid" status (Confirmed by default), the charge
 *   in J2Commerce's ledger, then J2Commerce's after-payment step, its order
 *   emails and the cart emptied;
 * - on its way (processing) or held for the merchant's review (held) → the
 *   "waiting" status (Pending by default) from New, a line once further;
 * - short of the amount (partially_paid), or expired unpaid → a line, the
 *   order as it was: the buyer may still pay a new page;
 * - a paid order goes back to waiting only when Orboni says money that paid
 *   it left the chain (the `payment_reversed` event, or the page's
 *   `review_reason`); nothing else downgrades it. Whichever of its pages is
 *   paid in full after that pays it again;
 * - an order whose status was changed in the store before its payment came
 *   is paid all the same, with a word to check it was not paid twice; one
 *   already approved, shipped, delivered or refunded keeps its status.
 *
 * Each change is J2Commerce's own (the status with its stock, downloads and
 * listeners, the ledger, the history line) and what this plugin keeps of
 * the page, in one transaction: what was not all done is done by the next
 * call, which Orboni makes by sending the webhook again, the buyer by coming
 * back, or the cron, for three days after the page closed (two after a
 * payment). The webhook's event is taken last.
 */
class Sync
{
    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    /** Webhook events remembered per order, so a retry or a replay adds nothing twice. */
    public const EVENTS_KEPT = 30;

    /** The order's newest pages that are read back. */
    public const PAGES_READ = 10;

    /** Seconds between two reads of an unpaid order by the cron. */
    public const RECHECK_SECONDS = 3000;

    /** An unpaid order is read back until this long after its page closed. */
    public const OPEN_SECONDS = 259200;

    /** A paid order, or one whose payment left the chain, is read back this long… */
    public const SETTLED_SECONDS = 172800;

    /** …every this many seconds. */
    public const SETTLED_RECHECK_SECONDS = 21600;

    /** What a call did: the page was applied. */
    public const RECEIVED = 'received';

    /** The event was taken before. */
    public const DUPLICATE = 'duplicate';

    /** Not this order's page, or no such order. */
    public const NONE = 'ignored';

    /** Another request has the order. */
    public const BUSY = 'busy';

    /** Orboni could not be asked, or no secret key is saved. */
    public const UNAVAILABLE = 'unavailable';

    /** J2Commerce did not save it all: the next call does the rest. */
    public const FAILED = 'failed';

    /** A page that was paid while another paid the order. */
    public const TWICE = 'twice';

    /** Seconds a request waits for another holding the same order. */
    public const LOCK_WAIT = 5;

    /** J2Commerce's kinds of status of an order not paid yet, which a payment moves on to "paid". */
    public const UNCONFIRMED = [OrderStatusHelper::TYPE_NEW, OrderStatusHelper::TYPE_OPEN, OrderStatusHelper::TYPE_CANCELLED, OrderStatusHelper::TYPE_FAILED];

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    public const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /**
     * The pages read back in this request, by id, as Orboni showed them.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $read = [];

    /** The lock this request holds while it works on an order. */
    private string $lock = '';

    /**
     * The step whose transaction is open, finished by finish() if another
     * extension ends the request inside it; or, with `after`, J2Commerce's
     * after-payment step under way.
     *
     * @var array<string, mixed>|null
     */
    private static ?array $open = null;

    public function __construct(private PaymentOrboni $plugin) {}

    /**
     * One of the order's pages, as Orboni shows it now, onto the order.
     *
     * @param  string  $event  the webhook's type, when a webhook brought it
     * @param  string  $eventId  the webhook event's id, when a webhook brought it
     * @return string one of the constants above
     */
    public function sync(string $orderId, string $sessionId, string $event = '', string $eventId = ''): string
    {
        return $this->locked($orderId, function (array $record, array $order) use ($orderId, $sessionId, $event, $eventId): string {
            if (! \in_array($sessionId, $record['sessions'], true)) {
                return self::NONE;
            }
            if ($eventId !== '' && \in_array($eventId, $record['events'], true)) {
                return self::DUPLICATE;
            }

            $session = $this->api()->getSession($sessionId);
            $this->read[$sessionId] = $session;
            if (! $this->belongs($orderId, $record, $session)) {
                $this->plugin->log(\sprintf('Order %s: session %s is not this order\'s; left alone.', $orderId, (string) ($session['id'] ?? '')), true);

                return self::NONE;
            }

            $this->apply($orderId, $order, $record, $session, $event);
            $this->afterPayment($orderId);

            // The current page's address and close time, for a later press of the button.
            if ($record['session_id'] === $sessionId && \is_string($session['url'] ?? null) && isset($session['expires_at'])
                && ($record['url'] !== $session['url'] || $record['expires_at'] !== (int) $session['expires_at'])) {
                State::save($orderId, ['url' => $session['url'], 'expires_at' => (int) $session['expires_at']]);
            }
            if ($eventId !== '') {
                $record = State::get($orderId) ?? $record;
                State::save($orderId, ['events' => \array_slice(array_merge($record['events'], [$eventId]), -self::EVENTS_KEPT)]);
            }

            return self::RECEIVED;
        });
    }

    /**
     * The order's newest pages, the oldest of them first: a buyer may have
     * paid any of them. Stops at the first Orboni does not answer for.
     *
     * @return string NONE for an order with no page, BUSY, UNAVAILABLE or
     *                FAILED when a page could not be applied, RECEIVED otherwise
     */
    public function check(string $orderId): string
    {
        $record = State::get($orderId);
        if ($record === null || $record['sessions'] === []) {
            return self::NONE;
        }

        $failed = '';
        foreach (\array_slice($record['sessions'], -self::PAGES_READ) as $sessionId) {
            $one = $this->sync($orderId, (string) $sessionId);
            if (\in_array($one, [self::BUSY, self::UNAVAILABLE, self::FAILED], true)) {
                $failed = $one;
            }
            if ($one === self::UNAVAILABLE) {
                break;
            }
        }

        return $failed !== '' ? $failed : self::RECEIVED;
    }

    /**
     * Fields of the order's record saved under its lock, so a sync running
     * meanwhile keeps its changes; with `$sessionId`, a page made for it,
     * added to its pages.
     *
     * @param  array<string, mixed>  $fields
     */
    public function put(string $orderId, array $fields, string $sessionId = ''): void
    {
        $db = self::db();
        $name = $this->lockName($orderId);
        try {
            $got = (int) $db->setQuery('SELECT GET_LOCK('.$db->quote($name).', '.self::LOCK_WAIT.')')->loadResult() === 1;
        } catch (\Throwable $e) {
            $got = false;
        }

        try {
            if ($sessionId !== '') {
                $record = State::get($orderId);
                $fields['sessions'] = array_merge($record !== null ? $record['sessions'] : [], [$sessionId]);
            }
            State::save($orderId, $fields);
        } finally {
            if ($got) {
                $this->release($name);
            }
        }
    }

    /**
     * Made for this order by this store: one of the order's own pages, its
     * number as the reference, this site's key in the metadata.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $session
     */
    public function belongs(string $orderId, array $record, array $session): bool
    {
        $id = (string) ($session['id'] ?? '');
        $metadata = isset($session['metadata']) && \is_array($session['metadata']) ? $session['metadata'] : [];

        return $id !== ''
            && \in_array($id, $record['sessions'], true)
            && (string) ($session['client_reference_id'] ?? '') === $orderId
            && (string) ($metadata['j2commerce_site'] ?? '') === $this->plugin->siteKey();
    }

    /** A line in the order's history under its current status, for the store only. */
    public function note(string $orderId, string $comment): void
    {
        if (! OrderHistoryHelper::add(orderId: $orderId, comment: $comment)) {
            $this->plugin->log(\sprintf('Order %s: the history line was not written: %s', $orderId, $comment), true);
        }
    }

    /**
     * The work with the order's record and the order, under a database lock:
     * the webhook, the buyer's return and the cron can land in the same
     * second.
     *
     * @param  callable(array<string, mixed>, array<string, mixed>): string  $work
     */
    private function locked(string $orderId, callable $work): string
    {
        $db = self::db();
        $name = $this->lockName($orderId);
        try {
            if ((int) $db->setQuery('SELECT GET_LOCK('.$db->quote($name).', '.self::LOCK_WAIT.')')->loadResult() !== 1) {
                return self::BUSY;
            }
        } catch (\Throwable $e) {
            $this->plugin->log(\sprintf('Order %s: it could not be locked: %s', $orderId, $e->getMessage()), true);

            return self::FAILED;
        }
        $this->lock = $name;

        try {
            $record = State::get($orderId);
            if ($record === null) {
                return self::NONE;
            }
            $order = State::order($orderId);
            if ($order === null) {
                $this->plugin->log(\sprintf('Order %s is gone from J2Commerce; its payment pages left alone.', $orderId), true);

                return self::NONE;
            }

            return $work($record, $order);
        } catch (ApiException $e) {
            $this->plugin->log(\sprintf('Order %s: Orboni could not be asked: %s', $orderId, $e->getMessage()), true);

            return self::UNAVAILABLE;
        } catch (\Throwable $e) {
            $this->plugin->log(\sprintf('Order %s: not all was saved, the next call does the rest: %s', $orderId, $e->getMessage()), true);

            return self::FAILED;
        } finally {
            $this->lock = '';
            $this->release($name);
        }
    }

    /**
     * @throws ApiException when no secret key is saved
     */
    private function api(): Api
    {
        $secret = $this->plugin->secretKey();
        if ($secret === '') {
            throw new ApiException('no secret key is saved', 'not_configured', 0);
        }

        return new Api($secret);
    }

    /**
     * "status:payment_status".
     *
     * @param  array<string, mixed>  $session
     */
    private static function state(array $session): string
    {
        return (string) ($session['status'] ?? '').':'.(string) ($session['payment_status'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $order  {@see State::order()}
     * @param  array<string, mixed>  $record  {@see State::get()}
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     */
    private function apply(string $orderId, array $order, array $record, array $session, string $event): void
    {
        $id = (string) $session['id'];
        $state = self::state($session);
        $last = (string) ($record['states'][$id] ?? '');

        // The buyer went back and chose another way to pay for the same order.
        if ((string) $order['orderpayment_type'] !== PaymentOrboni::ELEMENT && $record['paid_session'] === '') {
            if ($state === 'complete:paid' && $last !== $state) {
                $this->step($orderId, $order, $record, $session, null, Text::sprintf(
                    'PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_OTHER_METHOD',
                    $id,
                    Currencies::money($session, 'amount_received')
                ), false, ['finished' => true]);
                $this->plugin->log(\sprintf('Order %s: paid by session %s, but the order now uses %s.', $orderId, $id, $order['orderpayment_type']), true);
            } elseif ($last !== $state) {
                $this->keep($orderId, $record, $session);
            }

            return;
        }

        if ($record['paid_session'] !== '') {
            $this->afterPaid($orderId, $order, $record, $session, $event);

            return;
        }
        if ($last === $state) {
            return;
        }
        if ($state === 'complete:paid') {
            // A page paid while another paid the order pays it once that one is taken back.
            $this->complete($orderId, $order, $record, $session);

            return;
        }

        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');
        switch ($payment) {
            case 'processing':
                $this->wait($orderId, $order, $record, $session, Text::_('PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_PROCESSING'));

                return;

            case 'held':
                $this->wait($orderId, $order, $record, $session, Text::sprintf(
                    'PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_HELD',
                    (string) ($session['review_reason'] ?? '—')
                ));

                return;

            case 'partially_paid':
                $this->step($orderId, $order, $record, $session, null, Text::sprintf(
                    $status === 'expired' ? 'PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_PARTLY_CLOSED' : 'PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_PARTLY',
                    Currencies::money($session, 'amount_received'),
                    Currencies::money($session, 'amount_due')
                ));

                return;
        }

        // What was on its way is no longer on the chain, and nothing is paid.
        $gone = (explode(':', $last, 2)[1] ?? '') === 'processing';

        // A newer page (the buyer confirmed again) still counts; the order itself stays as it is.
        if ($status === 'expired' && $payment === 'unpaid' && $record['session_id'] === $id) {
            $this->step($orderId, $order, $record, $session, null,
                ($gone ? Text::_('PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_GONE').' ' : '').Text::_('PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_EXPIRED'));

            return;
        }
        if ($gone) {
            $this->step($orderId, $order, $record, $session, null, Text::_('PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_GONE'));

            return;
        }

        $this->keep($orderId, $record, $session);
    }

    /**
     * @param  array<string, mixed>  $order
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $session
     */
    private function complete(string $orderId, array $order, array $record, array $session): void
    {
        $id = (string) $session['id'];
        $asked = (int) ($session['amount_total'] ?? 0);
        $askedIn = strtoupper((string) ($session['currency'] ?? ''));
        [$due, $currency] = $this->plugin->due($order);

        // The order was edited to cost more (or another currency) after the buyer was sent to pay.
        if ($askedIn !== $currency || $asked < $due) {
            $this->step($orderId, $order, $record, $session, null, Text::sprintf(
                'PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_TOTAL_CHANGED',
                Currencies::format($asked, $askedIn),
                Currencies::format($due, $currency)
            ));

            return;
        }

        $current = (int) $order['order_state_id'];
        $type = OrderStatusHelper::getType($current);
        // 1.0.1 kept no status: what it left was New or the waiting one.
        $byHand = $record['left_status'] > 0
            ? $current !== $record['left_status']
            : $type !== OrderStatusHelper::TYPE_NEW && $current !== $this->plugin->statusWaiting();
        $note = $this->paidNote($session);
        if ($byHand) {
            // Its status changed in the store, not by this plugin: it may have been paid another way.
            $note .= ' '.Text::_('PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_BY_HAND');
        }

        // Approved, shipped, delivered or refunded by hand before the money came: kept as it is, nobody told again.
        $moves = \in_array($type, self::UNCONFIRMED, true);
        $paid = $this->plugin->statusPaid();
        $this->step($orderId, $order, $record, $session, $moves && $paid > 0 ? $paid : $current, $note, $moves, [
            'paid_session' => $id,
            'settled_at' => time(),
            'after' => $moves ? $id : '',
        ], '', [
            'transaction_id' => $id,
            'transaction_status' => 'Completed',
            'transaction_details' => (string) json_encode($this->details($session)),
        ], [$asked, $askedIn]);
        $this->plugin->log(\sprintf('Order %s: paid by session %s.', $orderId, $id));
    }

    /**
     * Money on its way or held: the order moves from New to the waiting
     * status, so J2Commerce counts it as placed; one already further along
     * gets the line only.
     *
     * @param  array<string, mixed>  $order
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $session
     */
    private function wait(string $orderId, array $order, array $record, array $session, string $comment): void
    {
        $waiting = $this->plugin->statusWaiting();
        if ($waiting > 0 && OrderStatusHelper::getType((int) $order['order_state_id']) === OrderStatusHelper::TYPE_NEW) {
            $this->step($orderId, $order, $record, $session, $waiting, $comment, false, [], '', ['transaction_status' => 'Pending']);

            return;
        }
        $this->step($orderId, $order, $record, $session, null, $comment);
    }

    /**
     * What Orboni says of an order already paid. A page that only reads as
     * not paid changes nothing: money left the chain when Orboni says so.
     *
     * @param  array<string, mixed>  $order
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $session
     */
    private function afterPaid(string $orderId, array $order, array $record, array $session, string $event): void
    {
        $id = (string) $session['id'];
        $state = self::state($session);
        $last = (string) ($record['states'][$id] ?? '');
        $paidHere = $state === 'complete:paid';
        $new = ($last === self::TWICE ? 'complete:paid' : $last) !== $state;

        if ($record['paid_session'] !== $id) {
            if ($paidHere && $new) {
                // Another of the order's pages was paid too: the buyer paid twice.
                $this->step($orderId, $order, $record, $session, null, Text::sprintf(
                    'PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_PAID_TWICE',
                    $id,
                    Currencies::money($session, 'amount_received')
                ), false, [], self::TWICE);
                $this->plugin->log(\sprintf('Order %s: paid twice, again by session %s.', $orderId, $id), true);
            } elseif ($new && $last !== self::TWICE) {
                $this->keep($orderId, $record, $session);
            }

            return;
        }

        $left = ! $paidHere && ($event === self::REVERSED || (string) ($session['review_reason'] ?? '') === 'reversed');
        if ($left && $new) {
            // Unpaid again here, so the page that is paid in full next, this one or another, pays it.
            $waiting = $this->plugin->statusWaiting();
            $this->step($orderId, $order, $record, $session, $waiting > 0 ? $waiting : null, Text::sprintf(
                'PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_REVERSED',
                Currencies::money($session, 'amount_received')
            ), false, ['paid_session' => '', 'settled_at' => time(), 'finished' => false, 'after' => ''], '', ['transaction_status' => 'Pending']);
            $this->plugin->log(\sprintf('Order %s: payment reversed on session %s.', $orderId, $id), true);
        } elseif ($new) {
            $this->keep($orderId, $record, $session);
        }

        if ($event === self::EXTRA) {
            $this->note($orderId, Text::sprintf('PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_EXTRA', Currencies::money($session, 'amount_received')));
        }
    }

    /**
     * Keeps what was applied for the page, with nothing for the order.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $session
     */
    private function keep(string $orderId, array $record, array $session): void
    {
        State::save($orderId, ['states' => [(string) $session['id'] => self::state($session)] + $record['states']]);
    }

    /**
     * A line in the order's history, with a new status or under the one it
     * has (`$status` null: a note for the store), and what this plugin keeps
     * of the page, in one transaction; the plugin's part is saved first.
     *
     * J2Commerce does not always say when it did not save an order (its
     * history helper swallows a refused line, and a status another request
     * moved first is left out of the save), so the step counts only when the
     * order has the status and its line is there. A mark saved before it
     * names the line: when both were written and the rest was not (a request
     * ended halfway), the next call finds them by the mark and saves only the
     * rest.
     *
     * @param  array<string, mixed>  $order
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $session
     * @param  array<string, mixed>  $fields  saved with it
     * @param  string  $kept  what is kept as applied, the page's state if empty
     * @param  array<string, string>  $transaction  the order's transaction fields
     * @param  array{0: int, 1: string}|null  $charge  the payment for J2Commerce's ledger
     */
    private function step(string $orderId, array $order, array $record, array $session, ?int $status, string $comment, bool $notify = false,
        array $fields = [], string $kept = '', array $transaction = [], ?array $charge = null): void
    {
        $db = self::db();
        $id = (string) $session['id'];
        $state = self::state($session);
        $current = (int) $order['order_state_id'];
        $target = $status ?? $current;
        $fields['states'] = [$id => $kept !== '' ? $kept : $state] + $record['states'];
        $fields['step'] = '';
        if ($status !== null) {
            $fields['left_status'] = $target;
        }

        $mark = explode('|', $record['step']);
        if (\count($mark) === 4 && $mark[0] === $id && $mark[1] === $state && $this->written($orderId, (int) $mark[2], $mark[3], $target)) {
            State::save($orderId, $fields);

            return;
        }

        $since = $this->lastHistoryId($orderId);
        $hash = sha1($comment);
        State::save($orderId, ['step' => implode('|', [$id, $state, $since, $hash])]);

        self::$open = ['sync' => $this, 'order' => $orderId, 'since' => $since, 'hash' => $hash, 'status' => $target];
        self::guard();

        $db->transactionStart(true);
        try {
            // First, so a row the database refuses stops the step before J2Commerce changes anything.
            State::save($orderId, $fields);
        } catch (\Throwable $e) {
            self::$open = null;
            $db->transactionRollback(true);

            throw $e;
        }

        $failure = null;
        try {
            if ($charge !== null) {
                $this->recordCharge($order, $id, $charge[0], $charge[1]);
            }
            if ($target !== $current || $transaction !== []) {
                $this->store($orderId, $target !== $current ? $target : 0, $transaction);
            }
            if (! OrderHistoryHelper::add(orderId: $orderId, comment: $comment, orderStateId: $target, notifyCustomer: $notify)) {
                throw new \RuntimeException('J2Commerce did not write the history line');
            }
        } catch (\Throwable $e) {
            $failure = $e;
        }

        try {
            if (! $this->written($orderId, $since, $hash, $target) || ! $this->holdsLock()) {
                throw $failure ?: new \RuntimeException('J2Commerce did not save the order\'s status and history');
            }
            $db->transactionCommit(true);
        } catch (\Throwable $e) {
            self::$open = null;
            $db->transactionRollback(true);

            throw $e;
        }
        self::$open = null;

        if ($failure !== null) {
            $this->plugin->log(\sprintf('Order %s: J2Commerce saved it, then something failed: %s', $orderId, $failure->getMessage()), true);
        }
    }

    /**
     * A new status (0: the same) and the transaction fields through
     * J2Commerce's own order table, so its status change runs as for any
     * payment: the stock, vouchers, downloads, its listeners and its own
     * history line.
     *
     * @param  array<string, string>  $transaction
     */
    private function store(string $orderId, int $stateId, array $transaction): void
    {
        $table = $this->plugin->orderTable();
        if (! $table->load(['order_id' => $orderId])) {
            throw new \RuntimeException('the order was not found to update');
        }
        if ($stateId > 0) {
            $table->order_state_id = $stateId;
        }
        foreach ($transaction as $field => $value) {
            $table->$field = $value;
        }
        if (! $table->store()) {
            throw new \RuntimeException('J2Commerce did not store it: '.$table->getError());
        }
    }

    /**
     * The payment in J2Commerce's ledger of the order (6.4 and later), before
     * the status: from 6.7 a store may hold a Confirmed status back until a
     * payment is recorded, and the order view shows it as paid. One row per
     * session — the ledger keeps a session's charge once, however often it
     * is read. A reversal is left out of it: that is no refund, and the
     * order's history says what happened.
     *
     * @param  array<string, mixed>  $order
     */
    private function recordCharge(array $order, string $sessionId, int $amount, string $currency): void
    {
        $ledger = 'J2Commerce\\Component\\J2commerce\\Administrator\\Helper\\OrderTransactionHelper';
        if (! class_exists($ledger)) {
            return;
        }

        try {
            $ledger::addCharge((int) $order['j2commerce_order_id'], PaymentOrboni::ELEMENT, $sessionId, $amount / 10 ** Currencies::decimals($currency), $currency);
        } catch (\Throwable $e) {
            $this->plugin->log(\sprintf('Order %s: the payment was not recorded in the ledger: %s', $order['order_id'], $e->getMessage()), true);
        }
    }

    /**
     * J2Commerce's after-payment step, once the payment is saved: its
     * after-payment listeners, the order emails and the cart emptied. Due
     * until it has run; when another extension ends the request inside it,
     * the next call runs it again.
     */
    private function afterPayment(string $orderId): void
    {
        $record = State::get($orderId);
        if ($record === null || $record['after'] === '' || $record['after'] !== $record['paid_session']) {
            return;
        }

        self::$open = ['sync' => $this, 'order' => $orderId, 'after' => true];
        self::guard();
        $table = $this->plugin->orderTable();
        if ($table->load(['order_id' => $orderId])) {
            $this->plugin->afterPaid($table);
        }
        self::$open = null;
        State::save($orderId, ['after' => '']);
    }

    private static function guard(): void
    {
        static $registered = false;
        if (! $registered) {
            $registered = true;
            register_shutdown_function([self::class, 'finish']);
        }
    }

    /**
     * Another extension ended the request inside a step: kept whole when
     * J2Commerce saved the order, or none of it. When the database connection
     * is gone by then (Joomla connects again), the open transaction is gone
     * with it: nothing is kept, and the answer is a 503, so Orboni sends the
     * webhook again. Inside the after-payment step, the answer is a 503 too:
     * the next call runs it again.
     */
    public static function finish(): void
    {
        $open = self::$open;
        self::$open = null;
        if ($open === null) {
            return;
        }

        $sync = $open['sync'];
        try {
            if (! empty($open['after'])) {
                if (! headers_sent()) {
                    http_response_code(503);
                }
                $sync->plugin->log(\sprintf('Order %s: another extension ended the request inside J2Commerce\'s after-payment step; the next call runs it again.', $open['order']), true);

                return;
            }
            $db = self::db();
            if ($sync->written($open['order'], $open['since'], $open['hash'], $open['status'])) {
                $db->transactionCommit(true);
                $sync->plugin->log(\sprintf('Order %s: another extension ended the request after J2Commerce saved it; kept.', $open['order']), true);
            } else {
                $db->transactionRollback(true);
                if (! headers_sent()) {
                    http_response_code(503);
                }
                $sync->plugin->log(\sprintf('Order %s: another extension ended the request inside the step; nothing kept, the next call does it.', $open['order']), true);
            }
        } catch (\Throwable $e) {
            $sync->plugin->log(\sprintf('Order %s: the request ended halfway: %s', $open['order'], $e->getMessage()), true);
        }
    }

    /** Whether the order has the status, with a line of its history after `$since` that has the comment hashed. */
    public function written(string $orderId, int $since, string $hash, int $status): bool
    {
        $db = self::db();
        $now = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('order_state_id'))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('order_id').' = '.$db->quote($orderId)))->loadResult();
        if ((int) $now !== $status) {
            return false;
        }

        $lines = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('comment'))
            ->from($db->quoteName('#__j2commerce_orderhistories'))
            ->where($db->quoteName('order_id').' = '.$db->quote($orderId))
            ->where($db->quoteName('j2commerce_orderhistory_id').' > '.$since))->loadColumn();
        foreach ((array) $lines as $line) {
            if (hash_equals($hash, sha1((string) $line))) {
                return true;
            }
        }

        return false;
    }

    private function lastHistoryId(string $orderId): int
    {
        $db = self::db();

        return (int) $db->setQuery($db->getQuery(true)
            ->select('MAX('.$db->quoteName('j2commerce_orderhistory_id').')')
            ->from($db->quoteName('#__j2commerce_orderhistories'))
            ->where($db->quoteName('order_id').' = '.$db->quote($orderId)))->loadResult();
    }

    /**
     * Whether this request still holds the order's lock: Joomla connects
     * again by itself when the connection drops, and the lock and the
     * transaction go with the old one.
     */
    private function holdsLock(): bool
    {
        $db = self::db();

        return $this->lock !== ''
            && (int) $db->setQuery('SELECT IS_USED_LOCK('.$db->quote($this->lock).') = CONNECTION_ID()')->loadResult() === 1;
    }

    private function release(string $name): void
    {
        $db = self::db();
        try {
            $db->setQuery('SELECT RELEASE_LOCK('.$db->quote($name).')')->execute();
        } catch (\Throwable $e) {
            // The connection is gone, and its lock with it.
        }
    }

    /** One lock per order, apart from other sites on the same database server. */
    private function lockName(string $orderId): string
    {
        $db = self::db();

        return 'orboni_j2c_'.substr(hash('sha256', Factory::getApplication()->get('db').'|'.$db->getPrefix().'|'.$orderId), 0, 40);
    }

    /**
     * What the order's transaction details show: the session, what was paid
     * and in what, test or live.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private function details(array $session): array
    {
        $payment = isset($session['payment']) && \is_array($session['payment']) ? $session['payment'] : [];

        return array_filter([
            'provider' => 'Orboni',
            'session' => (string) $session['id'],
            'amount_received' => Currencies::money($session, 'amount_received'),
            'coin' => isset($payment['coin']) ? (string) $payment['coin'] : null,
            'network' => isset($payment['chain']) ? $this->chainName((string) $payment['chain']) : null,
            'coin_amount' => isset($payment['amount']) ? (string) $payment['amount'] : null,
            'test' => empty($session['livemode']) ? true : null,
            'paid_at' => gmdate('Y-m-d H:i:s').' UTC',
        ], static fn ($value) => $value !== null);
    }

    /**
     * "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…."
     *
     * @param  array<string, mixed>  $session
     */
    private function paidNote(array $session): string
    {
        $payment = isset($session['payment']) && \is_array($session['payment']) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.Text::_('PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_TEST') : '';
        $late = ! empty($session['paid_late']) ? ' '.Text::_('PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_LATE') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            return Text::sprintf(
                'PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_PAID_WITH',
                (string) $payment['amount'],
                (string) $payment['coin'],
                $this->chainName((string) ($payment['chain'] ?? '')),
                Currencies::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return Text::sprintf('PLG_J2COMMERCE_PAYMENT_ORBONI_NOTE_PAID', Currencies::money($session, 'amount_received'), (string) $session['id']).$test.$late;
    }

    private function chainName(string $chain): string
    {
        return self::CHAIN_NAMES[$chain] ?? ucfirst($chain);
    }

    private static function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }
}

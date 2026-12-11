<?php

declare(strict_types=1);

namespace SilverShop\DeliveryScheduling\Email;

use Psr\Log\LoggerInterface;
use SilverShop\DeliveryScheduling\Extension\OrderSchedulingExtension;
use SilverShop\Model\Order;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Middleware\HTTPMiddleware;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\i18n\i18n;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\Queries\SQLUpdate;
use SilverStripe\View\SSViewer;
use Throwable;

/**
 * Sends "your order is scheduled" when the request is done: the order is saved by then, and so is what became of the
 * payment. An order that core couldn't save, or whose payment failed, gets no email.
 *
 * The order keeps that the email is due ({@see OrderSchedulingExtension}), because the payment can be confirmed in a
 * later request. One UPDATE takes it, so two processes that learn about the same payment can't both send it.
 *
 * Outside a request (a task, a job) the emails are sent when the script ends.
 */
class ScheduledEmailQueue implements HTTPMiddleware
{
    use Injectable;

    /** @var array<int, int> */
    private array $orderIDs = [];

    /** A request can start another one, e.g. to make a static page. */
    private int $depth = 0;

    private static bool $isRegistered = false;

    public function add(int $orderID): void
    {
        if ($orderID <= 0) {
            return;
        }
        $this->orderIDs[$orderID] = $orderID;

        if (!self::$isRegistered) {
            self::$isRegistered = true;
            register_shutdown_function(static fn () => static::singleton()->run());
        }
    }

    public function process(HTTPRequest $request, callable $delegate): HTTPResponse
    {
        $this->depth++;
        try {
            return $delegate($request);
        } finally {
            $this->depth--;
            if ($this->depth === 0) {
                static::singleton()->run();
            }
        }
    }

    public function run(): void
    {
        while ($this->orderIDs !== []) {
            $orderID = (int) array_shift($this->orderIDs);
            try {
                $this->handle($orderID);
            } catch (Throwable $throwable) {
                Injector::inst()->get(LoggerInterface::class)->error(
                    'ScheduledEmailQueue: order ' . $orderID . ' was not handled: ' . $throwable->getMessage(),
                    ['exception' => $throwable]
                );
            }
        }
    }

    /**
     * Send the email of this order if it is due and the order is certain.
     */
    protected function handle(int $orderID): void
    {
        $order = Order::get()->byID($orderID);
        if (
            !$order instanceof Order
            || $order->getField('ScheduledEmail') !== OrderSchedulingExtension::EMAIL_DUE
            || !$this->isCertain($order)
        ) {
            return;
        }

        $isWanted = $this->isWanted($order);
        if ($this->take($order, $isWanted) && $isWanted) {
            $this->asOnTheWebsite($order, static fn (): bool => DeliveryNotificationEmail::send_scheduled($order));
        }
    }

    /**
     * The order is paid, its payment is reserved or arranged (an invoice, pay at pick-up), or the shop works on it.
     * An order without any payment is one the site placed itself: there is nothing to wait for.
     */
    protected function isCertain(Order $order): bool
    {
        $status = (string) $order->Status;
        if (in_array($status, ['Cart', 'MemberCancelled', 'AdminCancelled', 'Sent', 'Complete'], true)) {
            return false;
        }
        $payments = $order->Payments();

        return $status === 'Processing' || $order->IsPaid() || !$payments->exists()
            || $payments->filter('Status', ['Authorized', 'Captured'])->exists();
    }

    /**
     * The shop's setting, or else: not when the confirmation of the order already tells the customer the same.
     */
    protected function isWanted(Order $order): bool
    {
        $setting = DeliveryNotificationEmail::config()->get('send_scheduled');
        if ($setting !== null) {
            return (bool) $setting;
        }

        $isShown = false;
        $order->extend('updateConfirmationShowsSchedule', $isShown);

        return !$isShown;
    }

    /**
     * True for the one process that gets it. Straight to the database, so nothing else of the order is touched.
     */
    private function take(Order $order, bool $isWanted): bool
    {
        $table = DataObject::getSchema()->tableForField(Order::class, 'ScheduledEmail');
        SQLUpdate::create('"' . $table . '"')
            ->addWhere(['"ID"' => (int) $order->ID, '"ScheduledEmail"' => OrderSchedulingExtension::EMAIL_DUE])
            ->assign(
                '"ScheduledEmail"',
                $isWanted ? OrderSchedulingExtension::EMAIL_SENT : OrderSchedulingExtension::EMAIL_NONE
            )
            ->execute();

        return DB::affected_rows() > 0;
    }

    /**
     * In the language of the order and with the templates of the website, also when the payment provider or somebody in
     * the CMS is the cause.
     *
     * @param callable(): bool $send
     */
    private function asOnTheWebsite(Order $order, callable $send): void
    {
        $themes = SSViewer::get_themes();
        $site = SSViewer::config()->uninherited('themes');
        $cms = (array) LeftAndMain::config()->uninherited('admin_themes');
        $isFromCMS = $site && $cms !== [] && array_diff($cms, $themes) === [];
        if ($isFromCMS) {
            SSViewer::set_themes($site);
        }

        $locale = (string) $order->Locale;
        $fluent = 'TractorCow\\Fluent\\State\\FluentState';
        try {
            if ($locale === '') {
                $send();
            } elseif (class_exists($fluent)) {
                $fluent::singleton()->withState(static function ($state) use ($locale, $send): void {
                    $state->setLocale($locale);
                    i18n::with_locale($locale, $send);
                });
            } else {
                i18n::with_locale($locale, $send);
            }
        } finally {
            if ($isFromCMS) {
                SSViewer::set_themes($themes);
            }
        }
    }
}

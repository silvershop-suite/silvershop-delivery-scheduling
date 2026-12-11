<?php

declare(strict_types=1);

namespace SilverShop\DeliveryScheduling\Tests\Email;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverShop\Checkout\OrderProcessor;
use SilverShop\DeliveryScheduling\Email\DeliveryNotificationEmail;
use SilverShop\DeliveryScheduling\Tests\Stub\OrderStub;
use SilverShop\DeliveryScheduling\Tests\Stub\TestItem;
use SilverShop\Model\Order;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\i18n\i18n;
use SilverStripe\Omnipay\GatewayInfo;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\Omnipay\Service\ServiceFactory;

/**
 * "Your order is scheduled": once, for an order that is saved and whose payment didn't fail. Orders are placed and paid
 * with core's OrderProcessor and omnipay.
 */
class ScheduledEmailTest extends FunctionalTest
{
    protected $usesDatabase = true;

    // Core undoes placing an order in a transaction of its own.
    protected $usesTransactions = false;

    protected static $required_extensions = [
        Order::class => [OrderStub::class],
    ];

    protected static $extra_dataobjects = [
        TestItem::class,
    ];

    private const CARD = [
        'name' => 'Ada Lovelace',
        'number' => '4242424242424242',
        'expiryMonth' => '12',
        'expiryYear' => '2040',
        'cvv' => '123',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('bcadd')) {
            $this->markTestSkipped("Paying goes through omnipay, whose money library needs bcmath.");
        }
        OrderStub::$isFailing = false;
        OrderStub::$isShown = false;
        $config = Config::modify();
        $config->set(Email::class, 'admin_email', 'shop@example.com');
        $config->set(Order::class, 'place_before_payment', true);
        $config->set(Order::class, 'send_receipt', false);
        $config->set(Payment::class, 'allowed_gateways', ['Dummy', 'Manual']);
        $config->set(GatewayInfo::class, 'Dummy', ['is_offsite' => false]);
        i18n::set_locale('en_US');
    }

    protected function tearDown(): void
    {
        OrderStub::$isFailing = false;
        OrderStub::$isShown = false;
        parent::tearDown();
    }

    public function testAnOrderThatIsPaidAtOnce(): void
    {
        $order = $this->place();
        $this->assertNotScheduled('placed, and not saved or paid for certain yet');
        $this->pay($order, 'Dummy', self::CARD);
        $this->endOfRequest();

        $this->assertSame('Paid', $this->reload($order)->Status);
        $this->assertScheduledOnce();
        $this->assertSame('Sent', $this->reload($order)->ScheduledEmail);
    }

    public function testAnOrderWhosePaymentFailed(): void
    {
        $order = $this->place();
        $this->pay($order, 'Dummy', ['number' => '4111111111111111'] + self::CARD);
        $this->endOfRequest();

        $this->assertSame('Unpaid', $this->reload($order)->Status);
        $this->assertNotScheduled('the card was refused');

        // The customer tries again, in another request.
        $this->pay($this->reload($order), 'Dummy', self::CARD);
        $this->endOfRequest();
        $this->assertScheduledOnce();
    }

    /**
     * Paid on the provider's own site: the payment is confirmed in a later request, perhaps more than once.
     */
    public function testAPaymentThatIsConfirmedLater(): void
    {
        $order = $this->place();
        $payment = Payment::create()->init('Dummy', 20, 'USD');
        $payment->OrderID = $order->ID;
        $payment->Status = 'PendingPurchase';
        $payment->write();
        $this->endOfRequest();
        $this->assertNotScheduled('the customer is still paying');

        $service = ServiceFactory::create()->getService($payment, ServiceFactory::INTENT_PURCHASE);
        $service->complete(['transactionReference' => 'tr_test2'], true);
        $this->endOfRequest();
        $this->assertSame('Paid', $this->reload($order)->Status);
        $this->assertScheduledOnce();

        $service->complete([], true);
        $this->reload($order)->update(['Status' => 'Processing'])->write();
        $this->endOfRequest();
        $this->assertNotScheduled('only once');
    }

    public function testAnOrderToPayLater(): void
    {
        $order = $this->place();
        $this->pay($order, 'Manual');
        $this->endOfRequest();

        $this->assertSame('Unpaid', $this->reload($order)->Status);
        $this->assertScheduledOnce();

        $this->reload($order)->update(['Status' => 'Paid'])->write();
        $this->endOfRequest();
        $this->assertNotScheduled('only once');
    }

    /**
     * A shop without omnipay payments, or an order that the site places itself.
     */
    public function testAnOrderWithoutAnyPayment(): void
    {
        $this->place();
        $this->endOfRequest();

        $this->assertScheduledOnce();
    }

    public function testTheShopTakesOverAnOrderThatWasNotPaid(): void
    {
        $order = $this->place();
        $this->pay($order, 'Dummy', ['number' => '4111111111111111'] + self::CARD);
        $this->endOfRequest();
        $this->reload($order)->update(['Status' => 'Processing'])->write();
        $this->endOfRequest();

        $this->assertScheduledOnce();
    }

    public function testNoEmailForAnOrderThatIsNotSaved(): void
    {
        $order = $this->cart();
        OrderStub::$isFailing = true;
        $this->assertFalse(OrderProcessor::create($order)->placeOrder());
        OrderStub::$isFailing = false;
        $this->endOfRequest();

        $this->assertSame('Cart', $this->reload($order)->Status);
        $this->assertNotScheduled('the order does not exist');
    }

    public function testAnOrderWithoutAChosenTime(): void
    {
        $order = $this->cart(['IsAsap' => 0]);
        $this->assertTrue(OrderProcessor::create($order)->placeOrder());
        $this->endOfRequest();

        $this->assertSame('None', $this->reload($order)->ScheduledEmail);
        $this->assertNotScheduled('nothing was chosen');
    }

    /**
     * Placed with an earlier version, which sent the email right away.
     */
    public function testAnOrderFromBeforeIsNotSentAgain(): void
    {
        $order = $this->cart(['Status' => 'Unpaid', 'Placed' => '2026-12-01 10:00:00']);
        $this->reload($order)->update(['Status' => 'Paid'])->write();
        $this->endOfRequest();

        $this->assertNotScheduled('it was sent when the order was placed');
    }

    /**
     * @return array<string, array{0: ?bool, 1: bool, 2: bool}>
     */
    public static function provideSettings(): array
    {
        return [
            'decide, the confirmation does not show it' => [null, false, true],
            'decide, the confirmation shows it' => [null, true, false],
            'always' => [true, true, true],
            'never' => [false, false, false],
        ];
    }

    #[DataProvider('provideSettings')]
    public function testTheSetting(?bool $setting, bool $isShown, bool $isExpected): void
    {
        Config::modify()->set(DeliveryNotificationEmail::class, 'send_scheduled', $setting);
        OrderStub::$isShown = $isShown;
        $order = $this->place();
        $this->endOfRequest();
        $isExpected ? $this->assertScheduledOnce() : $this->assertNotScheduled('not wanted');

        // The other email isn't part of the setting.
        $this->assertTrue($this->reload($order)->markOutForDelivery());
        $this->assertEmailSent('ada@example.com', null, 'Your order #' . $order->Reference . ' is on its way');
    }

    /**
     * Somebody of the shop, who works in another language, marks it as paid.
     */
    public function testItIsInTheLanguageOfTheOrder(): void
    {
        i18n::set_locale('nl_NL');
        $order = $this->place();
        $this->pay($order, 'Dummy', ['number' => '4111111111111111'] + self::CARD);
        $this->endOfRequest();

        i18n::set_locale('en_US');
        $this->reload($order)->update(['Status' => 'Paid'])->write();
        $this->endOfRequest();

        $this->assertSame('en_US', i18n::get_locale());
        $this->assertEmailSent(
            'ada@example.com',
            null,
            'Je bestelling #' . $order->Reference . ' is ingepland',
            '/Zo snel mogelijk/'
        );
    }

    /**
     * The module does this itself at the end of a request.
     */
    public function testARequestSendsIt(): void
    {
        $this->place();
        $this->get('Security/ping');

        $this->assertScheduledOnce();
    }

    // -----------------------------------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $fields
     */
    private function cart(array $fields = []): Order
    {
        $order = Order::create($fields + [
            'FirstName' => 'Ada',
            'Surname' => 'Lovelace',
            'Email' => 'ada@example.com',
            'IsAsap' => 1,
            'Status' => 'Cart',
        ]);
        $order->write();
        TestItem::create(['OrderID' => $order->ID, 'Quantity' => 1])->write();
        $order = $this->reload($order);
        $order->calculate();
        $order->write();

        return $order;
    }

    private function place(): Order
    {
        $order = $this->cart();
        $this->assertTrue(OrderProcessor::create($order)->placeOrder());

        return $order;
    }

    /**
     * @param array<string, string> $data
     */
    private function pay(Order $order, string $method, array $data = []): void
    {
        $this->assertNotNull(OrderProcessor::create($order)->makePayment($method, $data, '/', '/'));
    }

    private function endOfRequest(): void
    {
        // Not a class constant, so that these tests say what is wrong instead of stopping without the class.
        $queue = 'SilverShop\\DeliveryScheduling\\Email\\ScheduledEmailQueue';
        if (class_exists($queue)) {
            Injector::inst()->get($queue)->run();
        }
    }

    private function reload(Order $order): Order
    {
        $order = Order::get()->byID($order->ID);
        $this->assertInstanceOf(Order::class, $order);

        return $order;
    }

    private function assertScheduledOnce(): void
    {
        $this->assertEmailSent('ada@example.com', null, '/is scheduled$/', '/As soon as possible/');
        $this->clearEmails();
    }

    private function assertNotScheduled(string $why): void
    {
        $this->assertNull($this->findEmail('ada@example.com'), $why);
    }
}

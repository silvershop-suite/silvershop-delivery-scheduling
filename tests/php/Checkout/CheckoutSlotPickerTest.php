<?php

declare(strict_types=1);

namespace SilverShop\DeliveryScheduling\Tests\Checkout;

use SilverShop\DeliveryScheduling\Checkout\CheckoutSlotPicker;
use SilverShop\DeliveryScheduling\Forms\SchedulePickerField;
use SilverShop\DeliveryScheduling\Model\DeliverySlot;
use SilverShop\DeliveryScheduling\Tests\Stub\TestPickupMethod;
use SilverShop\DeliveryScheduling\Tests\UsesScheduleSettings;
use SilverShop\Model\Order;
use SilverShop\Shipping\Model\ShippingMethod;
use SilverShop\StoreLocations\Forms\WeeklyHoursField;
use SilverShop\StoreLocations\Model\OpeningException;
use SilverShop\StoreLocations\Model\StoreLocation;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\OptionsetField;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * The checkout field builder + the submit-value persistence, both exercised without a live shipping checkout.
 */
class CheckoutSlotPickerTest extends SapphireTest
{
    use UsesScheduleSettings;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        TestPickupMethod::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // Monday 2026-01-05 09:00, so the default DBDatetime::now() inside the picker is deterministic.
        DBDatetime::set_mock_now('2026-01-05 09:00:00');
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    private function mondaySlot(): DeliverySlot
    {
        $slot = DeliverySlot::create([
            'Weekday' => 1,
            'StartTime' => '17:00:00',
            'EndTime' => '18:00:00',
            'Mode' => DeliverySlot::MODE_BOTH,
            'Enabled' => 1,
        ]);
        $slot->write();

        return $slot;
    }

    public function testFieldsForBuildsOptionsetWithAsapAndWindows(): void
    {
        $slot = $this->mondaySlot();

        $fields = CheckoutSlotPicker::fieldsFor(Order::create());
        $field = $fields->dataFieldByName(CheckoutSlotPicker::FIELD);

        $this->assertInstanceOf(OptionsetField::class, $field);
        $source = $field->getSource();
        $this->assertArrayHasKey(CheckoutSlotPicker::ASAP, $source);
        $this->assertArrayHasKey($slot->ID . '|2026-01-05', $source);
    }

    public function testNoWindowsAndNoAsapShowsNoticeNotOptionset(): void
    {
        $this->scheduleSettings(['DeliveryScheduleAsap' => false]);
        // No slots created at all.

        $fields = CheckoutSlotPicker::fieldsFor(Order::create());

        $this->assertNull($fields->dataFieldByName(CheckoutSlotPicker::FIELD));
        $this->assertNotNull($fields->fieldByName(CheckoutSlotPicker::FIELD . '_None'));
    }

    public function testSchedulingDisabledReturnsNoFields(): void
    {
        $this->scheduleSettings(['DeliveryScheduleEnabled' => false]);
        $this->mondaySlot();

        $this->assertSame(0, CheckoutSlotPicker::fieldsFor(Order::create())->count());
    }

    public function testApplyAsap(): void
    {
        $this->mondaySlot();
        $order = Order::create();

        CheckoutSlotPicker::applyToOrder($order, [CheckoutSlotPicker::FIELD => CheckoutSlotPicker::ASAP]);

        $this->assertTrue((bool) $order->IsAsap);
        $this->assertSame(0, (int) $order->DeliverySlotID);
        $this->assertNotEmpty($order->RequestedDate);
    }

    public function testApplySpecificSlot(): void
    {
        $slot = $this->mondaySlot();
        $order = Order::create();

        CheckoutSlotPicker::applyToOrder($order, [CheckoutSlotPicker::FIELD => $slot->ID . '|2026-01-05']);

        $this->assertFalse((bool) $order->IsAsap);
        $this->assertSame($slot->ID, (int) $order->DeliverySlotID);
        $this->assertSame('2026-01-05', $order->RequestedDate);
    }

    public function testApplyUnrecognisedValueLeavesScheduleUntouched(): void
    {
        $order = Order::create();
        CheckoutSlotPicker::applyToOrder($order, [CheckoutSlotPicker::FIELD => 'not-a-valid-token']);

        $this->assertFalse((bool) $order->IsAsap);
        $this->assertSame(0, (int) $order->DeliverySlotID);
        $this->assertEmpty($order->RequestedDate);
    }

    public function testApplyWithNoFieldIsNoop(): void
    {
        $order = Order::create();
        CheckoutSlotPicker::applyToOrder($order, []);

        $this->assertFalse((bool) $order->IsAsap);
        $this->assertSame(0, (int) $order->DeliverySlotID);
    }

    public function testModeForDefaultsToBothWithoutSoftDeps(): void
    {
        $this->assertSame(DeliverySlot::MODE_BOTH, CheckoutSlotPicker::modeFor(Order::create()));
    }

    public function testApplyRefusesAWindowThatIsNotBookable(): void
    {
        // Audit M3: a crafted POST must not store a disabled, past or full window.
        $slot = $this->mondaySlot();
        $disabled = DeliverySlot::create(['Weekday' => 2, 'StartTime' => '10:00:00', 'Enabled' => 0]);
        $disabled->write();
        $full = DeliverySlot::create(['Weekday' => 3, 'StartTime' => '10:00:00', 'Enabled' => 1, 'Capacity' => 1]);
        $full->write();
        Order::create(['Status' => 'Paid', 'DeliverySlotID' => $full->ID, 'RequestedDate' => '2026-01-07'])->write();

        foreach ([$disabled->ID . '|2026-01-06', $slot->ID . '|2025-12-29', $full->ID . '|2026-01-07', $slot->ID . '|2026-01-06'] as $token) {
            $order = Order::create();
            $this->assertFalse(CheckoutSlotPicker::applyToOrder($order, [CheckoutSlotPicker::FIELD => $token]), $token);
            $this->assertSame(0, (int) $order->DeliverySlotID, $token);
            $this->assertEmpty($order->RequestedDate, $token);
        }
    }

    public function testApplyStoresADateOnlyChoice(): void
    {
        $this->scheduleSettings(['DeliveryScheduleMode' => 'date']);
        $order = Order::create();

        $this->assertTrue(CheckoutSlotPicker::applyToOrder($order, [CheckoutSlotPicker::FIELD => '0|2026-01-06']));
        $this->assertSame(0, (int) $order->DeliverySlotID);
        $this->assertSame('2026-01-06', $order->RequestedDate);
        $this->assertTrue($order->HasSchedule());

        $weekend = Order::create();
        $this->assertFalse(CheckoutSlotPicker::applyToOrder($weekend, [CheckoutSlotPicker::FIELD => '0|2026-01-10']), 'Saturday');
    }

    public function testDateOnlyFieldShowsDatesWithoutTimes(): void
    {
        $this->scheduleSettings(['DeliveryScheduleMode' => 'date', 'DeliveryScheduleAsap' => false]);

        $field = CheckoutSlotPicker::fieldsFor(Order::create())->dataFieldByName(CheckoutSlotPicker::FIELD);

        $this->assertInstanceOf(SchedulePickerField::class, $field);
        $this->assertArrayHasKey('0|2026-01-05', $field->getSource());
        $this->assertArrayNotHasKey('0|2026-01-10', $field->getSource(), 'Saturday is not a working day');
        $this->assertSame('0|2026-01-05', $field->getValue(), 'the earliest date is preselected');

        $keys = array_map('strval', array_keys($field->getSource()));
        $sorted = $keys;
        sort($sorted);
        $this->assertSame($sorted, $keys, 'dates are listed in date order');
    }

    public function testTheSinglePageComponentChecksTheValueInsteadOfTheField(): void
    {
        $this->scheduleSettings(['DeliveryScheduleMode' => 'date']);
        $component = \SilverShop\DeliveryScheduling\Checkout\DeliveryScheduleCheckoutComponent::create();
        $order = Order::create();

        $field = $component->getFormFields($order)->dataFieldByName(CheckoutSlotPicker::FIELD);
        $field->setValue('0|2026-01-10');
        $this->assertTrue($field->validate()->isValid() === false, 'a value outside the list is still refused');

        $this->assertTrue($component->validateData($order, [CheckoutSlotPicker::FIELD => '0|2026-01-06']));
        $this->expectException(\SilverStripe\Core\Validation\ValidationException::class);
        $component->validateData($order, [CheckoutSlotPicker::FIELD => '0|2026-01-10']);
    }

    public function testFieldChecksTheValueAgainstTheMethodChosenOnTheSameForm(): void
    {
        $field = SchedulePickerField::create(CheckoutSlotPicker::FIELD, 'When', [
            '0|2026-01-06' => 'Tue',
            '0|2026-01-07' => 'Wed',
        ])
            ->setOptionContexts(['0|2026-01-06' => ['pickup-1'], '0|2026-01-07' => ['pickup-2']])
            ->setMethodContexts([10 => 'pickup-1', 20 => 'pickup-2'])
            ->setDefaultContext('pickup-1');
        $form = Form::create(null, 'Form', FieldList::create(
            OptionsetField::create('ShippingMethodID', 'Method', [10 => 'High Street', 20 => 'Riverside']),
            $field
        ), FieldList::create());

        $form->loadDataFrom(['ShippingMethodID' => 20, CheckoutSlotPicker::FIELD => '0|2026-01-06']);
        $this->assertFalse($field->validate()->isValid(), "another store's date is refused");

        $form->loadDataFrom(['ShippingMethodID' => 20, CheckoutSlotPicker::FIELD => '0|2026-01-07']);
        $this->assertTrue($field->validate()->isValid());

        $form->loadDataFrom(['ShippingMethodID' => 10, CheckoutSlotPicker::FIELD => '0|2099-01-01']);
        $this->assertFalse($field->validate()->isValid(), 'a value outside the list is refused');
    }

    public function testChoiceIsCheckedAgainstTheChosenPickupStore(): void
    {
        if (!class_exists(ShippingMethod::class) || !class_exists(StoreLocation::class)) {
            $this->markTestSkipped('needs silvershop/shipping and silvershop-suite/store-locations');
        }
        Config::modify()->set(CheckoutSlotPicker::class, 'pickup_method_classes', [TestPickupMethod::class]);
        $this->scheduleSettings(['DeliveryScheduleMode' => 'date']);

        $hours = WeeklyHoursField::encode([1 => '09:00-18:00', 2 => '09:00-18:00', 3 => '09:00-18:00']);
        $highStreet = StoreLocation::create(['Title' => 'High Street', 'Timezone' => 'Europe/Amsterdam', 'RegularHours' => $hours]);
        $highStreet->write();
        $riverside = StoreLocation::create(['Title' => 'Riverside', 'Timezone' => 'Europe/Amsterdam', 'RegularHours' => $hours]);
        $riverside->write();
        OpeningException::create(['StoreLocationID' => $riverside->ID, 'DateFrom' => '2026-01-06', 'Type' => 'Closed'])->write();

        $atHighStreet = TestPickupMethod::create(['Name' => 'Collect at High Street', 'TestStoreID' => $highStreet->ID]);
        $atHighStreet->write();
        $atRiverside = TestPickupMethod::create(['Name' => 'Collect at Riverside', 'TestStoreID' => $riverside->ID]);
        $atRiverside->write();

        $context = CheckoutSlotPicker::contextForMethod($atRiverside);
        $this->assertSame('pickup-' . $riverside->ID, $context['key']);

        $order = Order::create();
        $this->assertTrue(CheckoutSlotPicker::isChoiceValid($order, '0|2026-01-06', (int) $atHighStreet->ID));
        $this->assertFalse(CheckoutSlotPicker::isChoiceValid($order, '0|2026-01-06', (int) $atRiverside->ID), 'Riverside is closed that day');
    }

    public function testEachOptionKnowsItsDayAndTime(): void
    {
        $slot = $this->mondaySlot();
        $slot->Capacity = 5;
        $slot->write();
        $field = CheckoutSlotPicker::fieldsFor(Order::create())->dataFieldByName(CheckoutSlotPicker::FIELD);

        $html = (string) $field->Field();
        $this->assertStringContainsString('data-day="2026-01-05" data-day-name="Today" data-day-date="Mon 5 Jan"', $html);
        $this->assertStringContainsString('data-day="2026-01-12" data-day-name="Monday" data-day-date="12 Jan"', $html);
        $this->assertStringContainsString('<span data-schedule-time-part>17:00–18:00</span>', $html);
        $this->assertStringContainsString('data-schedule-day-first', $html);
        $this->assertStringNotContainsString('left)', $html, 'how many orders still fit is not shown');

        Config::modify()->set(SchedulePickerField::class, 'day_first', false);
        $this->assertStringNotContainsString('data-schedule-day-first', (string) $field->Field());
    }

    public function testAnEarlierChoiceStaysSelected(): void
    {
        $slot = $this->mondaySlot();
        $order = Order::create(['DeliverySlotID' => $slot->ID, 'RequestedDate' => '2026-01-12']);
        $field = CheckoutSlotPicker::fieldsFor($order)->dataFieldByName(CheckoutSlotPicker::FIELD);
        $this->assertSame($slot->ID . '|2026-01-12', $field->getValue());

        $gone = Order::create(['DeliverySlotID' => $slot->ID, 'RequestedDate' => '2025-12-29']);
        $field = CheckoutSlotPicker::fieldsFor($gone)->dataFieldByName(CheckoutSlotPicker::FIELD);
        $this->assertSame(CheckoutSlotPicker::ASAP, $field->getValue(), 'a date in the past is not');
    }

    public function testAMethodThatAsksNothing(): void
    {
        $slot = $this->mondaySlot();
        $parcel = $this->method('Parcel', 'none');
        $this->assertSame(CheckoutSlotPicker::CONTEXT_NONE, CheckoutSlotPicker::contextForMethod($parcel)['key']);

        // Without script the list is sent along: accepted, but not stored, and an earlier choice goes.
        $order = Order::create(['DeliverySlotID' => $slot->ID, 'RequestedDate' => '2026-01-05']);
        $data = [CheckoutSlotPicker::FIELD => $slot->ID . '|2026-01-05'];
        $this->assertTrue(CheckoutSlotPicker::isChoiceValid($order, $data[CheckoutSlotPicker::FIELD], (int) $parcel->ID));
        $this->assertFalse(CheckoutSlotPicker::applyToOrder($order, $data, (int) $parcel->ID));
        $this->assertFalse($order->HasSchedule());

        $order = Order::create(['IsAsap' => true, 'RequestedDate' => '2026-01-05']);
        CheckoutSlotPicker::applyToOrder($order, [], (int) $parcel->ID);
        $this->assertFalse($order->HasSchedule(), 'also when nothing is sent');
    }

    public function testAMethodCanAskADayWhileTheShopUsesTimes(): void
    {
        $slot = $this->mondaySlot();
        $method = $this->method('Van', 'date');
        $context = CheckoutSlotPicker::contextForMethod($method);
        $this->assertSame('delivery-date', $context['key']);
        $this->assertTrue($context['dateOnly']);

        $order = Order::create();
        $this->assertTrue(CheckoutSlotPicker::isChoiceValid($order, '0|2026-01-06', (int) $method->ID));
        $this->assertFalse(CheckoutSlotPicker::isChoiceValid($order, $slot->ID . '|2026-01-05', (int) $method->ID));

        // The same choice as the shop's setting needs no context of its own.
        $this->assertSame('delivery', CheckoutSlotPicker::contextForMethod($this->method('Bike', 'slots'))['key']);
        $this->assertSame('delivery', CheckoutSlotPicker::contextForMethod($this->method('Car', 'default'))['key']);
    }

    public function testADividedWindowIsChosenPerBlock(): void
    {
        $slot = $this->mondaySlot();
        $slot->update(['EndTime' => '18:30:00', 'SplitMinutes' => 30, 'Capacity' => 1])->write();
        $this->assertSame([['17:00', '17:30'], ['17:30', '18:00'], ['18:00', '18:30']], $slot->blocks());

        $choice = $slot->ID . '|2026-01-05|17:30';
        $field = CheckoutSlotPicker::fieldsFor(Order::create())->dataFieldByName(CheckoutSlotPicker::FIELD);
        $this->assertArrayHasKey($choice, $field->getSource());
        $this->assertArrayNotHasKey($slot->ID . '|2026-01-05', $field->getSource(), 'not the whole window');
        $this->assertStringContainsString('<span data-schedule-time-part>17:30–18:00</span>', (string) $field->Field());

        $order = Order::create(['Status' => 'Paid']);
        $this->assertTrue(CheckoutSlotPicker::applyToOrder($order, [CheckoutSlotPicker::FIELD => $choice]));
        $order->write();
        $order = Order::get()->byID($order->ID);
        $this->assertSame('Monday 5 January 2026 · 17:30–18:00', $order->SelectedWindowSummary());
        $this->assertSame($choice, CheckoutSlotPicker::choiceOf($order));

        // The capacity (1) counts per block: 17:30 is full now, the others are not.
        $this->assertFalse(CheckoutSlotPicker::isChoiceValid(Order::create(), $choice));
        $this->assertTrue(CheckoutSlotPicker::isChoiceValid(Order::create(), $slot->ID . '|2026-01-05|17:00'));
        $this->assertFalse(CheckoutSlotPicker::isChoiceValid(Order::create(), $slot->ID . '|2026-01-05|17:15'), 'made up');

        // The order keeps its time when the shop changes the window later.
        $slot->update(['SplitMinutes' => 0, 'StartTime' => '12:00:00'])->write();
        $this->assertSame('Monday 5 January 2026 · 17:30–18:00', $order->SelectedWindowSummary());
    }

    public function testPreparationTimeCountsPerBlock(): void
    {
        DBDatetime::set_mock_now('2026-01-05 17:10:00');
        $slot = $this->mondaySlot();
        $slot->update(['EndTime' => '19:00:00', 'SplitMinutes' => 30, 'PrepMinutes' => 45])->write();
        $order = Order::create();

        $this->assertFalse(CheckoutSlotPicker::isChoiceValid($order, $slot->ID . '|2026-01-05|17:30'));
        $this->assertTrue(CheckoutSlotPicker::isChoiceValid($order, $slot->ID . '|2026-01-05|18:00'));
    }

    public function testBlocksThatDontFit(): void
    {
        $slot = DeliverySlot::create(['StartTime' => '17:00:00', 'EndTime' => '18:10:00', 'SplitMinutes' => 30]);
        $this->assertSame([['17:00', '17:30'], ['17:30', '18:00']], $slot->blocks(), 'the last ten minutes are not offered');

        $slot->SplitMinutes = 120;
        $this->assertSame([['17:00', '18:10']], $slot->blocks(), 'a block longer than the window: the whole window');
        $this->assertFalse($slot->isDivided());
    }

    private function method(string $name, string $choice): ShippingMethod
    {
        $method = ShippingMethod::create(['Name' => $name, 'ScheduleChoice' => $choice]);
        $method->write();

        return $method;
    }
}

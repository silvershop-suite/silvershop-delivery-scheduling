<?php

declare(strict_types=1);

namespace SilverShop\DeliveryScheduling\Extension;

use SilverShop\DeliveryScheduling\Email\DeliveryNotificationEmail;
use SilverShop\DeliveryScheduling\Email\ScheduledEmailQueue;
use SilverShop\DeliveryScheduling\Model\DeliverySlot;
use SilverShop\Model\Order;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\DatetimeField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDate;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * The order-level fulfilment window: the requested date, the chosen recurring {@link DeliverySlot}, and the
 * ASAP flag — one fact about the whole order (you get one delivery / one collection), never per line.
 *
 * It is the shared storage for BOTH self-delivery and click & collect pickup: whichever fulfilment method the
 * buyer picks, the chosen window lives in these same fields. It also carries a light dispatch layer
 * (OutForDelivery datetime + the one-shot email), mirroring click-and-collect's ready-for-pickup transition.
 *
 * @property ?string $RequestedDate
 * @property bool $IsAsap
 * @property ?string $OutForDelivery
 * @property string $ScheduledEmail None | Due | Sent: the email that confirms the chosen window
 * @property int $DeliverySlotID
 * @method DeliverySlot DeliverySlot()
 * @extends Extension<Order>
 */
class OrderSchedulingExtension extends Extension
{
    /** There is no email to send: no chosen window, or placed before this was kept. */
    public const EMAIL_NONE = 'None';

    /** It is sent as soon as the order is certain. */
    public const EMAIL_DUE = 'Due';

    public const EMAIL_SENT = 'Sent';

    private static array $db = [
        'RequestedDate' => 'Date',
        // The chosen block of a divided window; empty when the whole window was chosen.
        'RequestedStart' => 'Time',
        'RequestedEnd' => 'Time',
        'IsAsap' => 'Boolean',
        'OutForDelivery' => 'Datetime',
        'ScheduledEmail' => "Enum('None,Due,Sent','None')",
    ];

    private static array $has_one = [
        'DeliverySlot' => DeliverySlot::class,
    ];

    /**
     * Pending out-for-delivery sends keyed by {@see spl_object_id()} of the owning order, captured in
     * onBeforeWrite and consumed in onAfterWrite. Extension instances are reused across owners, so this is
     * keyed, never a bare scalar (the pattern click-and-collect uses for the ready-for-pickup mail).
     *
     * @var array<int, bool>
     */
    private array $pendingOutForDelivery = [];

    /**
     * Whether the order carries a chosen fulfilment window (a scheduled slot, a requested date, or ASAP).
     */
    public function HasSchedule(): bool
    {
        $owner = $this->getOwner();

        return (bool) $owner->getField('IsAsap')
            || (int) $owner->getField('DeliverySlotID') > 0
            || (string) $owner->getField('RequestedDate') !== '';
    }

    public function IsAsapDelivery(): bool
    {
        return (bool) $this->getOwner()->getField('IsAsap');
    }

    /**
     * The chosen recurring window, or null for an ASAP / unscheduled order.
     */
    public function ScheduledSlot(): ?DeliverySlot
    {
        $id = (int) $this->getOwner()->getField('DeliverySlotID');
        if ($id <= 0) {
            return null;
        }

        $slot = DeliverySlot::get()->byID($id);

        return $slot instanceof DeliverySlot ? $slot : null;
    }

    /**
     * Human-readable chosen window for emails, the order admin and the confirmation page, or an empty string.
     */
    public function SelectedWindowSummary(): string
    {
        if ($this->IsAsapDelivery()) {
            return _t(self::class . '.Asap', 'As soon as possible');
        }

        $owner = $this->getOwner();
        $date = (string) $owner->getField('RequestedDate');
        $slot = $this->ScheduledSlot();
        if ($date === '' && $slot === null) {
            return '';
        }

        $parts = [];
        if ($date !== '') {
            // In the shop's language ("Thursday 10 December 2026", "donderdag 10 december 2026").
            $field = DBDate::create('RequestedDate');
            $field->setValue(substr($date, 0, 10));
            $nice = (string) $field->Format('EEEE d MMMM y');
            $parts[] = $nice !== '' ? $nice : $date;
        }
        $range = DeliverySlot::range((string) $owner->RequestedStart, (string) $owner->RequestedEnd)
            ?: (string) $slot?->TimeRange();
        if ($range !== '') {
            $parts[] = $range;
        }

        return implode(' · ', $parts);
    }

    /**
     * On placement, note that the chosen window is to be confirmed to the buyer. Core calls this just before it saves
     * the order and can still undo everything, so the note is saved with the order or not at all. The email itself
     * follows when the order is certain, see {@see ScheduledEmailQueue}.
     */
    public function onPlaceOrder(): void
    {
        if (!$this->HasSchedule() || DeliveryNotificationEmail::config()->get('send_scheduled') === false) {
            return;
        }

        $owner = $this->getOwner();
        $owner->setField('ScheduledEmail', self::EMAIL_DUE);
        ScheduledEmailQueue::singleton()->add((int) $owner->ID);
    }

    /**
     * The shop marks the order as paid, or starts working on it.
     */
    public function onStatusChange(): void
    {
        $owner = $this->getOwner();
        if ($owner->getField('ScheduledEmail') === self::EMAIL_DUE) {
            ScheduledEmailQueue::singleton()->add((int) $owner->ID);
        }
    }

    /**
     * Stamp the order out for delivery. Idempotent; the empty->set transition emails the buyer once.
     */
    public function markOutForDelivery(): bool
    {
        $owner = $this->getOwner();
        if ($owner->getField('OutForDelivery')) {
            return false;
        }

        $owner->setField('OutForDelivery', DBDatetime::now()->Rfc2822());
        $owner->write();

        return true;
    }

    public function IsOutForDelivery(): bool
    {
        return (bool) $this->getOwner()->getField('OutForDelivery');
    }

    /**
     * Capture an empty->set OutForDelivery transition so onAfterWrite can fire the email exactly once (whether
     * set via {@link markOutForDelivery()} or by editing the CMS field directly).
     */
    public function onBeforeWrite(): void
    {
        $owner = $this->getOwner();
        $changed = $owner->getChangedFields(['OutForDelivery'], DataObject::CHANGE_VALUE);
        if (!isset($changed['OutForDelivery'])) {
            return;
        }

        $before = $changed['OutForDelivery']['before'] ?? null;
        $after = $changed['OutForDelivery']['after'] ?? null;
        if (empty($before) && !empty($after)) {
            $this->pendingOutForDelivery[spl_object_id($owner)] = true;
        }
    }

    public function onAfterWrite(): void
    {
        $owner = $this->getOwner();
        $key = spl_object_id($owner);
        if (empty($this->pendingOutForDelivery[$key])) {
            return;
        }

        unset($this->pendingOutForDelivery[$key]);
        DeliveryNotificationEmail::send_out_for_delivery($owner);
    }

    public function updateCMSFields(FieldList $fields): void
    {
        $owner = $this->getOwner();
        if (!$owner->isInDB()) {
            return;
        }

        $fields->findOrMakeTab('Root.Scheduling', _t(self::class . '.Tab', 'Delivery scheduling'));

        $summary = $this->SelectedWindowSummary();
        if ($summary !== '') {
            $fields->addFieldToTab('Root.Scheduling', LiteralField::create(
                'ScheduledWindow',
                '<div class="field"><label class="left">'
                . Convert::raw2xml(_t(self::class . '.Window', 'Requested window'))
                . '</label><div class="middleColumn"><p class="form__field-description">'
                . Convert::raw2xml($summary)
                . '</p></div></div>'
            ));
        }

        $fields->addFieldToTab(
            'Root.Scheduling',
            DatetimeField::create('OutForDelivery', _t(self::class . '.OutForDelivery', 'Out for delivery'))
                ->setDescription(_t(
                    self::class . '.OutForDeliveryDesc',
                    'Set this to notify the customer their order is on its way. Saving emails them once.'
                ))
        );
    }
}

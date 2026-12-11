<?php

declare(strict_types=1);

namespace SilverShop\DeliveryScheduling\Extension;

use SilverShop\DeliveryScheduling\Email\ScheduledEmailQueue;
use SilverStripe\Core\Extension;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\ORM\DataObject;

/**
 * A payment that came in or was arranged can be what "your order is scheduled" was waiting for.
 *
 * @extends Extension<Payment&static>
 */
class PaymentSchedulingExtension extends Extension
{
    public function onBeforeWrite(): void
    {
        $payment = $this->getOwner();
        if (
            in_array($payment->getField('Status'), ['Authorized', 'Captured'], true)
            && $payment->getChangedFields(['Status', 'OrderID'], DataObject::CHANGE_VALUE) !== []
        ) {
            ScheduledEmailQueue::singleton()->add((int) $payment->getField('OrderID'));
        }
    }
}

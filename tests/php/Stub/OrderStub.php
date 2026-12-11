<?php

declare(strict_types=1);

namespace SilverShop\DeliveryScheduling\Tests\Stub;

use RuntimeException;
use SilverShop\Model\Order;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Another module that fails after the order is written, while core can still undo it; and a confirmation that shows the
 * chosen window.
 *
 * @extends Extension<Order>
 */
class OrderStub extends Extension implements TestOnly
{
    public static bool $isFailing = false;

    public static bool $isShown = false;

    public function onAfterWrite(): void
    {
        if (self::$isFailing && $this->getOwner()->Status !== 'Cart') {
            throw new RuntimeException('Something else went wrong');
        }
    }

    public function updateConfirmationShowsSchedule(bool &$isShown): void
    {
        $isShown = $isShown || self::$isShown;
    }
}

<?php

declare(strict_types=1);

namespace SilverShop\DeliveryScheduling\Tests\Stub;

use SilverShop\Model\OrderItem;
use SilverStripe\Dev\TestOnly;

/**
 * An order line of 20 without a product: the clean room has no site with a Page class to write one.
 */
class TestItem extends OrderItem implements TestOnly
{
    private static string $table_name = 'DeliveryScheduling_TestItem';

    public function Buyable(): mixed
    {
        return null;
    }

    public function UnitPrice(): float
    {
        return 20;
    }
}

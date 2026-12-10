<?php

declare(strict_types=1);

namespace SilverShop\DeliveryScheduling\Extension;

use SilverStripe\Core\Extension;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;

/**
 * What a shipping method (silvershop/shipping) asks the customer: nothing, a day, or a day and a time. A carrier that
 * plans its own delivery needs nothing; the shop's own delivery or pickup in the store usually does. The default
 * follows Settings → Shop.
 *
 * @property ?string $ScheduleChoice
 * @extends Extension<\SilverShop\Shipping\Model\ShippingMethod>
 */
class ShippingMethodScheduleExtension extends Extension
{
    public const CHOICE_DEFAULT = 'default';

    public const CHOICE_NONE = 'none';

    public const CHOICE_DATE = 'date';

    public const CHOICE_SLOTS = 'slots';

    private static array $db = [
        'ScheduleChoice' => "Enum('default,none,date,slots','default')",
    ];

    protected function updateCMSFields(FieldList $fields): void
    {
        $fields->removeByName('ScheduleChoice');
        $fields->addFieldToTab(
            'Root.Main',
            DropdownField::create('ScheduleChoice', _t(self::class . '.Choice', 'Customer chooses'), [
                self::CHOICE_DEFAULT => _t(self::class . '.ChoiceDefault', 'As set under Settings > Shop'),
                self::CHOICE_NONE => _t(self::class . '.ChoiceNone', 'Nothing, e.g. for a parcel service'),
                self::CHOICE_DATE => _t(self::class . '.ChoiceDate', 'A day'),
                self::CHOICE_SLOTS => _t(self::class . '.ChoiceSlots', 'A day and a time'),
            ])->setDescription(_t(
                self::class . '.ChoiceDesc',
                'What the checkout asks about the delivery or pickup moment when this method is chosen.'
            ))
        );
    }
}

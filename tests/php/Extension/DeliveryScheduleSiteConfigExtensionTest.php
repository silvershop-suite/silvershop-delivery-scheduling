<?php

declare(strict_types=1);

namespace SilverShop\DeliveryScheduling\Tests\Extension;

use SilverShop\DeliveryScheduling\Extension\DeliveryScheduleSiteConfigExtension;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\Tab;
use SilverStripe\Forms\TabSet;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The date settings get a tab of their own under Settings > Shop. They used to go straight into "Root.Shop" before
 * silvershop/core made that tab, so Settings showed two tabs called "Shop".
 */
class DeliveryScheduleSiteConfigExtensionTest extends SapphireTest
{
    protected $usesDatabase = true;

    public function testOneShopTabWithTheDatesAsASubTab(): void
    {
        $fields = SiteConfig::current_site_config()->getCMSFields();

        $shopTabs = array_filter(
            $fields->fieldByName('Root')->getChildren()->toArray(),
            static fn ($tab): bool => $tab->getName() === 'Shop'
        );
        $this->assertCount(1, $shopTabs);
        $this->assertNotNull($fields->fieldByName('Root.Shop.ShopTabs.DeliverySchedule.DeliveryScheduleEnabled'));
    }

    /**
     * Nothing saved means Monday to Friday, so the form shows those boxes ticked (it used to show none: the form loads
     * the saved value over a value set in updateCMSFields()). A saved choice shows as it is.
     */
    public function testWorkingDaysShowMondayToFridayWhenNothingIsSaved(): void
    {
        $config = SiteConfig::current_site_config();
        $config->DeliveryScheduleWorkingDays = '';
        $form = Form::create(null, 'Form', $config->getCMSFields(), FieldList::create());
        $form->loadDataFrom($config);
        $this->assertSame(['1', '2', '3', '4', '5'], array_map('strval', array_values((array) $form->Fields()
            ->dataFieldByName('DeliveryScheduleWorkingDays')->getValueArray())));

        $config->DeliveryScheduleWorkingDays = '["2","6"]';
        $form->loadDataFrom($config);
        $this->assertSame(['2', '6'], array_map('strval', array_values((array) $form->Fields()
            ->dataFieldByName('DeliveryScheduleWorkingDays')->getValueArray())));
    }

    public function testATabOfItsOwnWithoutTheShopTabs(): void
    {
        $fields = FieldList::create(TabSet::create('Root', Tab::create('Main')));
        $extension = new DeliveryScheduleSiteConfigExtension();
        $extension->setOwner(SiteConfig::current_site_config());
        $extension->updateCMSFields($fields);

        $this->assertNotNull($fields->fieldByName('Root.DeliverySchedule.DeliveryScheduleEnabled'));
    }
}

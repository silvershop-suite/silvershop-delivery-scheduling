<?php

declare(strict_types=1);

namespace SilverShop\DeliveryScheduling\Forms;

use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\OptionsetField;
use SilverStripe\Model\ArrayData;
use SilverStripe\View\Requirements;

/**
 * The date / time choice of the checkout. One radio list that holds the choices of every fulfilment context on the
 * form (delivery, pickup, pickup at each store), because the shipping method is chosen on the same form: each option
 * carries the contexts it is valid for, and a small script shows only the options of the selected shipping method.
 * With script the customer picks a day first and then one of that day's times.
 *
 * On submit the field checks the value against the context of the submitted shipping method, using choices that
 * are computed again for that request: a crafted value, another store's date or a date that has become unavailable
 * is refused with a message.
 */
class SchedulePickerField extends OptionsetField
{
    /** The context of a shipping method that asks nothing: no choice is needed, and one that is sent is ignored. */
    public const CONTEXT_NONE = 'none';

    /**
     * Let the customer pick a day first and then a time. Off: one list of every date and time, as it is sent (for a
     * site that builds its own picker on it).
     */
    private static bool $day_first = true;

    /** @var array<string, array{Day: string, DayName: string, DayDate: string, DayShort: string, Time: string}> */
    private array $optionDays = [];

    /** @var array<string, string> context key => title above the days */
    private array $contextTitles = [];

    /** @var array<string, string[]> option value => context keys it is valid for */
    private array $optionContexts = [];

    /** @var array<int, string> shipping method ID => context key */
    private array $methodContexts = [];

    private string $defaultContext = '';

    private bool $checksContext = true;

    /**
     * @param array<string, string[]> $optionContexts
     */
    public function setOptionContexts(array $optionContexts): static
    {
        $this->optionContexts = $optionContexts;

        return $this;
    }

    /**
     * @param array<int, string> $methodContexts
     */
    public function setMethodContexts(array $methodContexts): static
    {
        $this->methodContexts = $methodContexts;

        return $this;
    }

    /**
     * The day and time of each option, for the two-step choice.
     *
     * @param array<string, array{Day: string, DayName: string, DayDate: string, DayShort: string, Time: string}> $days
     */
    public function setOptionDays(array $days): static
    {
        $this->optionDays = $days;

        return $this;
    }

    /**
     * @param array<string, string> $titles
     */
    public function setContextTitles(array $titles): static
    {
        $this->contextTitles = $titles;

        return $this;
    }

    public function setDefaultContext(string $context): static
    {
        $this->defaultContext = $context;

        return $this;
    }

    /**
     * Turn off the field's own context check when something else checks the value against the shipping method (the
     * single-page checkout component), so the customer doesn't get the same message twice.
     */
    public function setChecksContext(bool $checks): static
    {
        $this->checksContext = $checks;

        return $this;
    }

    public function getDefaultContext(): string
    {
        return $this->defaultContext;
    }

    /**
     * The option values valid for a context.
     *
     * @return string[]
     */
    public function valuesForContext(string $context): array
    {
        $values = [];
        foreach ($this->optionContexts as $value => $contexts) {
            if (in_array($context, $contexts, true)) {
                $values[] = (string) $value;
            }
        }

        return $values;
    }

    /**
     * The context of the shipping method submitted on the same form, else the default context.
     */
    public function submittedContext(): string
    {
        $form = $this->getForm();
        if ($form !== null) {
            foreach ($form->Fields()->dataFields() as $field) {
                if (str_ends_with((string) $field->getName(), 'ShippingMethodID')) {
                    $id = (int) $field->dataValue();
                    if (isset($this->methodContexts[$id])) {
                        return $this->methodContexts[$id];
                    }
                }
            }
        }

        return $this->defaultContext;
    }

    public function getAttributes()
    {
        $attributes = [
            'data-schedule-picker' => '1',
            'data-schedule-methods' => (string) json_encode((object) $this->methodContexts),
            'data-schedule-default' => $this->defaultContext,
        ];
        if (static::config()->get('day_first')) {
            $attributes += [
                'data-schedule-day-first' => '1',
                'data-schedule-titles' => (string) json_encode((object) $this->contextTitles),
                'data-schedule-time-label' => _t(self::class . '.Time', 'Time'),
                'data-schedule-later' => _t(self::class . '.Later', 'Later'),
                'data-schedule-later-days' => _t(self::class . '.LaterDays', 'more days'),
            ];
        }

        return array_merge(parent::getAttributes(), $attributes);
    }

    public function Field($properties = [])
    {
        Requirements::css('silvershop-suite/delivery-scheduling:client/dist/schedule-picker.css');
        Requirements::javascript('silvershop-suite/delivery-scheduling:client/dist/schedule-picker.js');

        return parent::Field($properties);
    }

    public function validate(): ValidationResult
    {
        $result = parent::validate();
        if (!$result->isValid() || !$this->checksContext) {
            return $result;
        }

        $context = $this->submittedContext();
        if ($context === self::CONTEXT_NONE) {
            return $result;
        }

        $value = (string) $this->getValue();
        $valid = $this->valuesForContext($context);

        if ($value === '') {
            if ($valid !== []) {
                $result->addFieldError($this->getName(), _t(self::class . '.Required', 'Please choose a date.'));
            }
        } elseif (!in_array($value, $valid, true)) {
            $result->addFieldError($this->getName(), _t(
                self::class . '.Unavailable',
                'This date is not available (any more) for the chosen delivery or pickup. Please choose another one.'
            ));
        }

        return $result;
    }

    protected function getFieldOption($value, $title, $odd)
    {
        $option = parent::getFieldOption($value, $title, $odd);
        if ($option instanceof ArrayData) {
            $option->setField('Contexts', implode(' ', $this->optionContexts[(string) $value] ?? []));
            $days = $this->optionDays[(string) $value]
                ?? ['Day' => '', 'DayName' => (string) $title, 'DayDate' => '', 'DayShort' => '', 'Time' => ''];
            foreach ($days as $name => $text) {
                $option->setField($name, $text);
            }
        }

        return $option;
    }
}

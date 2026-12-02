<?php

namespace Restruct\AI\Admin;

use SilverStripe\ORM\Filters\LessThanOrEqualFilter;

/**
 * "Up to and including this date" for a datetime column: a bare date (Y-m-d, what a DateField submits) is compared
 * up to 23:59:59 of that day. LessThanOrEqualFilter alone reads it as midnight, so the chosen day's own rows would be
 * left out of a "to" filter.
 */
class DayEndFilter extends LessThanOrEqualFilter
{
    public function setValue($value)
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value))) {
            $value = trim($value) . ' 23:59:59';
        }
        return parent::setValue($value);
    }
}

<?php

namespace Restruct\AI\Tests\Stub;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Widens PageEligibility for the 'markdown' context (1.4.0, issue #1): lets redirector pages back in, so a test can
 * check that the /llms.txt SQL prefilter does not drop a page the per-page check would allow.
 */
class TestPageEligibilityExtension extends Extension implements TestOnly
{
    public function updateIsEligible(bool &$eligible, $page, string $context = ''): void
    {
        if ($context === 'markdown' && is_a($page, 'SilverStripe\\CMS\\Model\\RedirectorPage')) {
            $eligible = true;
        }
    }
}

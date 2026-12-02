<?php

namespace Restruct\AI\Tests\Stub;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Makes every write of the extended record fail, to test what a lost usage-log row does.
 */
class FailingWriteExtension extends Extension implements TestOnly
{
    protected function onBeforeWrite()
    {
        throw new \RuntimeException('simulated write failure');
    }
}

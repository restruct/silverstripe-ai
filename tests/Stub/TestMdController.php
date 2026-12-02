<?php

namespace Restruct\AI\Tests\Stub;

use SilverStripe\Control\Controller;
use SilverStripe\Dev\TestOnly;

/**
 * A non-page route, to prove .md URLs that are no page still reach their own controller.
 */
class TestMdController extends Controller implements TestOnly
{
    public function index()
    {
        return 'CONTROLLER-OUTPUT';
    }
}

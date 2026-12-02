<?php

namespace Restruct\AI\Tests\Stub;

use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\TestOnly;

/**
 * A page visible to one customer through data in the SESSION, not through a Member: the shape of a page that a
 * project's canView() opens to a visitor logged in at an external system (security review 2026-12-02, M3). Reads
 * the session both ways page code does: the current controller's request, and the Injector's request.
 */
class TestSessionGateExtension extends Extension implements TestOnly
{
    public const SESSION_KEY = 'TestSessionGateCustomer';

    public function canView($member = null)
    {
        if ($this->owner->URLSegment !== 'customer-only') {
            return null;
        }
        $sessions = [];
        # SS5 has has_curr() (curr() warns without one); SS6 dropped it and curr() returns null
        $controller = method_exists(Controller::class, 'has_curr') ? (Controller::has_curr() ? Controller::curr() : null) : Controller::curr();
        if ($controller && $controller->getRequest()->hasSession()) {
            $sessions[] = $controller->getRequest()->getSession();
        }
        if (Injector::inst()->has(HTTPRequest::class) && Injector::inst()->get(HTTPRequest::class)->hasSession()) {
            $sessions[] = Injector::inst()->get(HTTPRequest::class)->getSession();
        }
        foreach ($sessions as $session) {
            if ($session->get(self::SESSION_KEY)) {
                return true;
            }
        }
        # Not open to anyone else (null would fall through to the page's own CanViewType)
        return false;
    }
}

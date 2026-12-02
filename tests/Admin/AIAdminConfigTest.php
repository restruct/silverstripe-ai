<?php

namespace Restruct\AI\Tests\Admin;

use Restruct\AI\Admin\AIAdmin;
use SilverStripe\Dev\SapphireTest;

/**
 * The AI section's tabs and access are config (2026-12-01), so the base admin names no other module's class.
 * A check that another module's tab lands after the base tabs belongs with that module.
 */
class AIAdminConfigTest extends SapphireTest
{
    protected $usesDatabase = true;

    public function testAnyConfiguredCodeOpensTheSection(): void
    {
        $admin = AIAdmin::create();
        $member = $this->createMemberWithPermission('SOME_MODULE_VIEW');
        $this->assertFalse($admin->canView($member));

        AIAdmin::config()->merge('view_permission_codes', ['SOME_MODULE_VIEW']);
        $this->assertTrue($admin->canView($member));
    }
}

<?php

namespace Restruct\AI\Tests\Admin;

use Restruct\AI\Model\AIPrompt;
use Restruct\AI\Model\AIUsageLog;
use Restruct\AI\Prompt\PromptRegistry;
use Restruct\AI\Usage\AIUsageGuard;
use SilverStripe\Dev\FunctionalTest;

class AIAdminTest extends FunctionalTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        AIUsageGuard::config()->set('features', ['test_feature' => ['label' => 'Test feature', 'monthly_cap' => 5]]);
        AIUsageLog::create(['Feature' => 'test_feature', 'Provider' => 'anthropic', 'Model' => 'claude-x',
            'InputTokens' => 1200, 'OutputTokens' => 300, 'CacheReadTokens' => 50])->write();
    }

    public function testUsageTabShowsSummaryWithEstimatedEuros(): void
    {
        $this->logInWithPermission(AIUsageLog::PERMISSION_VIEW);

        $response = $this->get('admin/ai');
        $this->assertSame(200, $response->getStatusCode());
        $body = $response->getBody();
        $this->assertStringContainsString('Monthly usage', $body);
        $this->assertStringContainsString('Test feature', $body);
        $this->assertStringContainsString('1.200', $body);
        # The quote promises cost per feature per month, in euros (RE-FINANCE, 2026-11-11). English since the
        # CMS labels became translatable (2026-12-01): the Dutch header is in lang/nl.yml
        $this->assertStringContainsString('Estimated cost (€)', $body);
    }

    public function testPromptTabNeedsItsOwnPermission(): void
    {
        PromptRegistry::config()->set('prompts', ['test.p' => ['title' => 'Test prompt', 'body' => 'Default text']]);
        PromptRegistry::singleton()->ensureRecords();
        $prompt = AIPrompt::get()->filter('Key', 'test.p')->first();
        $promptTab = 'admin/ai/' . str_replace('\\', '-', AIPrompt::class);

        # Usage permission only: the prompt record cannot be opened
        $this->logInWithPermission(AIUsageLog::PERMISSION_VIEW);
        $this->assertStringNotContainsString('Test prompt', (string) $this->get($promptTab)->getBody());
        $this->assertNotSame(200, $this->get($promptTab . '/EditForm/field/' . str_replace('\\', '-', AIPrompt::class) . '/item/' . $prompt->ID . '/edit')->getStatusCode());

        $this->logOut();
        $this->logInWithPermission(AIPrompt::PERMISSION_EDIT);
        $edit = $this->get($promptTab . '/EditForm/field/' . str_replace('\\', '-', AIPrompt::class) . '/item/' . $prompt->ID . '/edit');
        $this->assertSame(200, $edit->getStatusCode());
        $this->assertStringContainsString('Default text', $edit->getBody());

    }

    public function testPromptOnlyMemberSeesNoUsage(): void
    {
        $this->logInWithPermission(AIPrompt::PERMISSION_EDIT);
        $response = $this->get('admin/ai');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('Monthly usage', $response->getBody());
        $this->assertStringNotContainsString('claude-x', $response->getBody());
    }

    public function testNoPermissionNoSection(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        # Without either AI permission the section is refused (LeftAndMain answers with a redirect or 403);
        # don't follow redirects, or the landing page elsewhere in the CMS reads as a 200
        $this->autoFollowRedirection = false;
        $this->assertNotSame(200, $this->get('admin/ai')->getStatusCode());
    }
}

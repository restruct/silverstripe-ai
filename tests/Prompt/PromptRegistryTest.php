<?php

namespace Restruct\AI\Tests\Prompt;

use Restruct\AI\Model\AIPrompt;
use Restruct\AI\Prompt\PromptRegistry;
use SilverStripe\Dev\SapphireTest;

class PromptRegistryTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        PromptRegistry::config()->set('prompts', [
            'test.classify' => ['title' => 'Classify', 'body' => 'Classify {{message}} for {{ audience }}.'],
        ]);
    }

    public function testDefaultIsRenderedWithPlaceholders(): void
    {
        $this->assertSame(
            'Classify hello for editors.',
            PromptRegistry::singleton()->render('test.classify', ['message' => 'hello', 'audience' => 'editors'])
        );
    }

    public function testUnknownPlaceholderStays(): void
    {
        $this->assertSame('Classify hello for {{ audience }}.', PromptRegistry::singleton()->render('test.classify', ['message' => 'hello']));
    }

    public function testCallSiteDefaultForUnregisteredKey(): void
    {
        $this->assertSame('Hi Ann', PromptRegistry::singleton()->render('test.unregistered', ['name' => 'Ann'], 'Hi {{name}}'));
    }

    public function testUnknownKeyWithoutDefaultThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PromptRegistry::singleton()->render('test.nothing');
    }

    public function testCmsOverrideWinsAndKeepsHistory(): void
    {
        PromptRegistry::singleton()->ensureRecords();
        $prompt = AIPrompt::get()->filter('Key', 'test.classify')->first();
        $this->assertNotNull($prompt, 'ensureRecords() creates one row per registered key');
        $this->assertSame('Classify', $prompt->Title);

        $prompt->Body = 'Sort {{message}}.';
        $prompt->Notes = 'shorter';
        $prompt->write();
        $this->assertSame('Sort hello.', PromptRegistry::singleton()->render('test.classify', ['message' => 'hello']));

        # Emptying the override falls back to the default; both edits stay in the history
        $prompt->Body = '';
        $prompt->Notes = 'back to default';
        $prompt->write();
        $this->assertSame('Classify hello for x.', PromptRegistry::singleton()->render('test.classify', ['message' => 'hello', 'audience' => 'x']));
        $this->assertSame(['back to default', 'shorter', null], array_map(
            fn($v) => $v ?: null,
            $prompt->Versions()->sort('Version', 'DESC')->column('Notes')
        ));
    }

    public function testEnsureRecordsIsIdempotentAndSyncsTitles(): void
    {
        PromptRegistry::singleton()->ensureRecords();
        PromptRegistry::config()->set('prompts', ['test.classify' => ['title' => 'Classify v2', 'body' => 'x']]);
        PromptRegistry::singleton()->ensureRecords();
        $this->assertSame(1, AIPrompt::get()->filter('Key', 'test.classify')->count());
        $this->assertSame('Classify v2', AIPrompt::get()->filter('Key', 'test.classify')->first()->Title);
    }
}

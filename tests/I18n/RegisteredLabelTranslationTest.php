<?php

namespace Restruct\AI\Tests\I18n;

use Restruct\AI\Model\AIPrompt;
use Restruct\AI\Prompt\PromptRegistry;
use Restruct\AI\Usage\AIUsageGuard;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\Messages\MessageProvider;
use SilverStripe\ORM\DataObject;

/**
 * Issue #3: a module that registers a feature or a prompt ships the CMS label/title for it in its own lang files,
 * under AIUsageGuard.Feature_<feature> and PromptRegistry.Title_<key with dots as underscores>. Without such a
 * key the config label/title shows as before.
 */
class RegisteredLabelTranslationTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        AIUsageGuard::config()->set('features', [
            'test_translated' => ['label' => 'Translated feature'],
            'test_untranslated' => ['label' => 'Untranslated feature'],
            'test_unlabelled' => [],
        ]);
        PromptRegistry::config()->set('prompts', [
            'test.translated' => ['title' => 'Translated prompt', 'body' => 'x'],
            'test.untranslated' => ['title' => 'Untranslated prompt', 'body' => 'y'],
        ]);
        # Stands in for a consuming module's lang file: a provider that knows only these two keys and otherwise
        # returns the default, as the real provider does for a missing key. SapphireTest restores the Injector.
        Injector::inst()->registerService(new class implements MessageProvider {
            private const MESSAGES = [
                AIUsageGuard::class . '.Feature_test_translated' => 'Vertaalde functie',
                PromptRegistry::class . '.Title_test_translated' => 'Vertaalde prompt',
            ];

            public function translate($entity, $default, $injection)
            {
                return self::MESSAGES[$entity] ?? $default;
            }

            public function pluralise($entity, $default, $injection, $count)
            {
                return is_array($default) ? (string) reset($default) : (string) $default;
            }
        }, MessageProvider::class);
        DataObject::reset();
    }

    protected function tearDown(): void
    {
        DataObject::reset();
        parent::tearDown();
    }

    public function testFeatureLabelIsTranslatedWhenTheKeyExists(): void
    {
        $guard = AIUsageGuard::singleton();
        $this->assertSame('Vertaalde functie', $guard->labelFor('test_translated'));
        $this->assertSame('Untranslated feature', $guard->labelFor('test_untranslated'));
        # No label in config: the feature key, as before
        $this->assertSame('test_unlabelled', $guard->labelFor('test_unlabelled'));
        $this->assertSame('test_unknown', $guard->labelFor('test_unknown'));
    }

    public function testPromptTitleIsTranslatedAtDisplayTimeOnly(): void
    {
        PromptRegistry::singleton()->ensureRecords();
        $translated = AIPrompt::get()->filter('Key', 'test.translated')->first();
        $untranslated = AIPrompt::get()->filter('Key', 'test.untranslated')->first();

        $this->assertSame('Vertaalde prompt', $translated->getTitleNice());
        $this->assertSame('Untranslated prompt', $untranslated->getTitleNice());
        # The database keeps the config title: the sync does not rewrite it per locale
        $this->assertSame('Translated prompt', $translated->Title);
        PromptRegistry::singleton()->ensureRecords();
        $this->assertSame('Translated prompt', AIPrompt::get()->byID($translated->ID)->Title);
    }

    public function testCmsShowsTheTranslatedPromptTitle(): void
    {
        PromptRegistry::singleton()->ensureRecords();
        $prompt = AIPrompt::get()->filter('Key', 'test.translated')->first();

        $summary = $prompt->summaryFields();
        $this->assertArrayHasKey('TitleNice', $summary);
        $this->assertArrayNotHasKey('Title', $summary);
        # Same column heading as the Title field had
        $this->assertSame($prompt->fieldLabel('Title'), $summary['TitleNice']);

        $field = $prompt->getCMSFields()->dataFieldByName('TitleNice');
        $this->assertNotNull($field);
        # dataValue(): Value() is SS5 only, getValue() SS6 only
        $this->assertSame('Vertaalde prompt', $field->dataValue());
        $this->assertNull($prompt->getCMSFields()->dataFieldByName('Title'));

        # Searching by title still works: the search form keeps the Title database field
        $this->assertArrayHasKey('Title', $prompt->searchableFields());
    }
}

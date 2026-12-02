<?php

namespace Restruct\AI\Tests\I18n;

use Restruct\AI\Admin\AIAdmin;
use Restruct\AI\Model\AIPrompt;
use Restruct\AI\Model\AIUsageLog;
use Restruct\AI\Usage\AIUsageGuard;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\i18n\i18n;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use Symfony\Component\Yaml\Yaml;

/**
 * The CMS labels resolve in both shipped languages, and the language files cover every _t() key the code uses:
 * a key missing from a file falls back to the English default silently, which no other test would notice.
 */
class TranslationTest extends FunctionalTest
{
    protected $usesDatabase = true;

    private const LANG_DIR = __DIR__ . '/../../lang';

    protected function setUp(): void
    {
        parent::setUp();
        i18n::set_locale('en_US');
        # fieldLabels() caches per class, not per locale
        DataObject::reset();
    }

    protected function tearDown(): void
    {
        i18n::set_locale('en_US');
        DataObject::reset();
        parent::tearDown();
    }

    /**
     * @return array<string, array<string, mixed>> class => entity => text, one language file
     */
    private function lang(string $language): array
    {
        $parsed = Yaml::parseFile(self::LANG_DIR . '/' . $language . '.yml');
        $this->assertIsArray($parsed[$language] ?? null, $language . '.yml has a top-level "' . $language . '" key');
        return $parsed[$language];
    }

    public function testEnglishAndDutchFilesHaveTheSameKeys(): void
    {
        $keys = function (array $lang): array {
            $out = [];
            foreach ($lang as $class => $entities) {
                foreach ($entities as $entity => $text) {
                    $out[] = $class . '.' . $entity . (is_array($text) ? '[' . implode(',', array_keys($text)) . ']' : '');
                }
            }
            sort($out);
            return $out;
        };
        $this->assertSame($keys($this->lang('en')), $keys($this->lang('nl')));
    }

    public function testEveryKeyInTheCodeIsInTheLanguageFiles(): void
    {
        $en = $this->lang('en');
        $nl = $this->lang('nl');
        $found = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src'));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            if (!preg_match('/^namespace\s+([^;]+);/m', $code, $ns) || !preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $code, $cls)) {
                continue;
            }
            $class = $ns[1] . '\\' . $cls[1];
            # The form this module uses throughout: _t(__CLASS__ . '.KEY', 'Default')
            preg_match_all("/_t\(\s*__CLASS__\s*\.\s*'\.([A-Za-z_.]+)'/", $code, $m);
            foreach ($m[1] as $entity) {
                $found++;
                $this->assertArrayHasKey($entity, $en[$class] ?? [], "en.yml lacks {$class}.{$entity}");
                $this->assertArrayHasKey($entity, $nl[$class] ?? [], "nl.yml lacks {$class}.{$entity}");
            }
        }
        # Control: the scan must find the calls at all, or this test proves nothing
        $this->assertGreaterThan(30, $found);
    }

    public function testLabelsResolveInEnglishAndDutch(): void
    {
        $this->assertSame('Input tokens', AIUsageLog::singleton()->fieldLabel('InputTokens'));
        $this->assertSame('AI prompts', AIPrompt::singleton()->i18n_plural_name());
        $this->assertSame('Edit AI prompts', AIPrompt::singleton()->providePermissions()[AIPrompt::PERMISSION_EDIT]['name']);

        i18n::set_locale('nl_NL');
        DataObject::reset();
        $this->assertSame('Invoertokens', AIUsageLog::singleton()->fieldLabel('InputTokens'));
        $this->assertSame('Wanneer', AIUsageLog::singleton()->summaryFields()['Created']);
        $this->assertSame('Aangepast in CMS', AIPrompt::singleton()->summaryFields()['IsOverriddenNice']);
        $this->assertSame('AI-prompts', AIPrompt::singleton()->i18n_plural_name());
        $this->assertSame('AI-prompts bewerken', AIPrompt::singleton()->providePermissions()[AIPrompt::PERMISSION_EDIT]['name']);
        $this->assertSame('AI-gebruik en -kosten bekijken', AIUsageLog::singleton()->providePermissions()[AIUsageLog::PERMISSION_VIEW]['name']);
        $this->assertSame('AI', AIAdmin::menu_title());
    }

    public function testUsageSummaryFollowsTheMemberLocale(): void
    {
        AIUsageGuard::config()->set('features', ['test_feature' => ['label' => 'Test feature', 'monthly_cap' => 5]]);
        AIUsageLog::create(['Feature' => 'test_feature', 'Provider' => 'anthropic', 'Model' => 'claude-x',
            'InputTokens' => 1200, 'OutputTokens' => 300])->write();

        # LeftAndMain::init() switches to the member's own locale
        $member = Member::get()->byID($this->logInWithPermission(AIUsageLog::PERMISSION_VIEW));
        $member->Locale = 'nl_NL';
        $member->write();

        $body = $this->get('admin/ai')->getBody();
        $this->assertStringContainsString('Maandelijks gebruik', $body);
        $this->assertStringContainsString('Geschatte kosten (€)', $body);
        $this->assertStringNotContainsString('Monthly usage', $body);
    }
}

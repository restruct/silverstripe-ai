<?php

namespace Restruct\AI\Model;

use Restruct\AI\Prompt\PromptRegistry;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordViewer;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\TextareaField;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Permission;
use SilverStripe\Security\PermissionProvider;
use SilverStripe\Versioned\Versioned;

/**
 * A CMS override of one registered prompt. Empty Body = the code/YAML default is used.
 *
 * Versioned without stages: every save is a new version (the history), and there is no draft/publish step, so
 * a saved edit is in use on the next call. Rows are created for each registered key on dev/build, so editors
 * see every prompt there is; keys are never created or renamed by hand.
 *
 * @property string $Key
 * @property string $Title
 * @property string $Body
 * @property string $Notes
 * @mixin Versioned
 */
class AIPrompt extends DataObject implements PermissionProvider
{
    public const PERMISSION_EDIT = 'AI_EDIT_PROMPTS';

    private static string $table_name = 'AIPrompt';

    private static string $singular_name = 'AI prompt';

    private static string $plural_name = 'AI prompts';

    private static array $db = [
        'Key' => 'Varchar(100)',
        'Title' => 'Varchar(255)',
        # The override; empty = default from code/YAML
        'Body' => 'Text',
        # Why it was changed - kept per version, so the history reads as a changelog
        'Notes' => 'Varchar(255)',
    ];

    private static array $indexes = [
        'Key' => ['type' => 'unique', 'columns' => ['Key']],
    ];

    private static array $extensions = [
        Versioned::class . '.versioned',
    ];

    private static string $default_sort = '"Key" ASC';

    # Names only: summaryFields() then takes each column's label from fieldLabels(), i.e. from lang/*.yml
    private static array $summary_fields = [
        'Key',
        # The translated title (#3); the Title db field stays searchable through searchable_fields below
        'TitleNice',
        'IsOverriddenNice',
        'LastEdited',
    ];

    # The search form the summary fields gave before TitleNice (a getter, so not searchable) replaced Title there
    private static array $searchable_fields = [
        'Key',
        'Title',
        'LastEdited',
    ];

    /**
     * Translatable labels, under the framework's own db_<Field> keys for the db fields (the defaults here, where
     * the label is not just the field name), plus the summary columns that are no db field.
     */
    public function fieldLabels($includerelations = true)
    {
        $labels = parent::fieldLabels($includerelations);
        $labels['Body'] = _t(__CLASS__ . '.db_Body', 'Prompt (override)');
        $labels['Notes'] = _t(__CLASS__ . '.db_Notes', 'Reason for this change');
        # The translated title column keeps the Title field's own label
        $labels['TitleNice'] = $labels['Title'];
        $labels['IsOverriddenNice'] = _t(__CLASS__ . '.IsOverriddenNice', 'Edited in CMS');
        $labels['LastEdited'] = _t(__CLASS__ . '.LastEdited', 'Last changed');
        return $labels;
    }

    public function IsOverriddenNice(): string
    {
        return trim((string) $this->Body) !== ''
            ? _t(__CLASS__ . '.OVERRIDDEN_YES', 'yes')
            : _t(__CLASS__ . '.OVERRIDDEN_NO', 'no (default)');
    }

    /**
     * The title as the CMS shows it: the translation under PromptRegistry.Title_<key> when a lang file has one (#3:
     * a module that registers a prompt ships its title there), else the stored title. Translated at display time,
     * so the database keeps the config title and PromptRegistry::ensureRecords() does not rewrite it per locale.
     * Dots in the key become underscores, because _t() reads the dot as its class/entity separator.
     */
    public function getTitleNice(): string
    {
        return _t(PromptRegistry::class . '.Title_' . str_replace('.', '_', (string) $this->Key), (string) $this->Title);
    }

    public function getCMSFields()
    {
        $fields = FieldList::create();
        $fields->push(ReadonlyField::create('Key', $this->fieldLabel('Key')));
        # TitleNice: the translated title (#3), read-only like the stored one it replaces here
        $fields->push(ReadonlyField::create('TitleNice', $this->fieldLabel('Title'), $this->getTitleNice()));
        // $fields->push(ReadonlyField::create('Title', $this->fieldLabel('Title')));
        # The translation is escaped as text; {example} is then swapped for the one bit of markup, so a translator
        # never writes HTML
        $help = htmlspecialchars(_t(
            __CLASS__ . '.PLACEHOLDER_HELP',
            'Placeholders like {example} are filled in by the code that uses this prompt. Leave the text empty to use the default below.'
        ), ENT_QUOTES);
        $fields->push(LiteralField::create('PlaceholderHelp', '<p class="form__field-description">'
            . str_replace('{example}', '<code>{{name}}</code>', $help) . '</p>'));
        $fields->push(TextareaField::create('Body', $this->fieldLabel('Body'))->setRows(18));
        $fields->push(TextareaField::create('Notes', $this->fieldLabel('Notes'))->setRows(2));
        $fields->push(ReadonlyField::create(
            'DefaultBody',
            _t(__CLASS__ . '.DEFAULT_BODY', 'Default (from code)'),
            PromptRegistry::singleton()->defaultFor((string) $this->Key)
        ));

        if ($this->isInDB()) {
            $history = GridField::create(
                'History',
                _t(__CLASS__ . '.HISTORY', 'History'),
                $this->Versions(),
                GridFieldConfig_RecordViewer::create()
            );
            $history->getConfig()->removeComponentsByType(\SilverStripe\Forms\GridField\GridFieldViewButton::class);
            $history->getConfig()->getComponentByType(\SilverStripe\Forms\GridField\GridFieldDataColumns::class)
                ?->setDisplayFields([
                    'Version' => _t(__CLASS__ . '.HISTORY_VERSION', 'Version'),
                    'LastEdited' => _t(__CLASS__ . '.HISTORY_SAVED', 'Saved'),
                    'Notes' => _t(__CLASS__ . '.HISTORY_REASON', 'Reason'),
                    'BodyExcerpt' => _t(__CLASS__ . '.HISTORY_TEXT', 'Text'),
                ]);
            $fields->push($history);
        }

        $this->extend('updateCMSFields', $fields);
        return $fields;
    }

    public function BodyExcerpt(): string
    {
        $body = trim((string) $this->Body);
        return $body === '' ? _t(__CLASS__ . '.EXCERPT_DEFAULT', '(default)') : mb_strimwidth(preg_replace('/\s+/', ' ', $body), 0, 120, '...');
    }

    public function requireDefaultRecords()
    {
        parent::requireDefaultRecords();
        PromptRegistry::singleton()->ensureRecords();
    }

    public function canView($member = null)
    {
        return Permission::check(self::PERMISSION_EDIT, 'any', $member);
    }

    public function canEdit($member = null)
    {
        return Permission::check(self::PERMISSION_EDIT, 'any', $member);
    }

    public function canDelete($member = null)
    {
        # Deleting would only reset to the default, and lose the history
        return false;
    }

    public function canCreate($member = null, $context = [])
    {
        return false;
    }

    public function providePermissions()
    {
        return [
            self::PERMISSION_EDIT => [
                'name' => _t(__CLASS__ . '.PERMISSION_EDIT', 'Edit AI prompts'),
                # Same text as the other AI permissions: the CMS groups permissions by this string
                'category' => _t(__CLASS__ . '.PERMISSION_CATEGORY', 'AI'),
            ],
        ];
    }
}

<?php

namespace Restruct\AI\Admin;

use Restruct\AI\Model\AIPrompt;
use Restruct\AI\Model\AIUsageLog;
use Restruct\AI\Usage\AIUsageReport;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Security\Permission;
use SilverStripe\Security\Security;

/**
 * CMS section for AI: usage (a monthly summary - month x feature, tokens, estimated cost in euros and the cap -
 * above the raw call log)
 * and the editable prompts.
 * Other modules add tabs of their own by YAML (managed_models + view_permission_codes), e.g. a site assistant's
 * question log: its rows check their own canView(), so the tab is listed for everyone in the section and shows rows
 * only to holders of its permission.
 * Such a tab must stay a real managed model, NOT hidden through getManagedModels() (tried 2026-11-25):
 * ModelAdmin::init() then throws "Invalid Model class" (a 500) for the tab's URL, and a WAF that guards ModelAdmin
 * URLs treats that URL as a scanner probe, so a member with an old bookmark could get their IP banned.
 * Since 2026-12-01 this class names no other module's class: tabs and their permissions come from config.
 *
 * @api config managed_models (a list: a module's YAML entries are appended after the tabs here) and
 *      view_permission_codes
 */
class AIAdmin extends ModelAdmin
{
    private static string $url_segment = 'ai';

    private static string $menu_title = 'AI';

    private static string $menu_icon_class = 'font-icon-chart-line';

    private static array $managed_models = [
        AIUsageLog::class,
        AIPrompt::class,
        # Other modules append their tabs by config (see the class docblock)
    ];

    /**
     * Members holding ANY of these codes may open the section (canView()); each tab's records still check their own
     * permission. A module that adds a tab through managed_models adds its view permission here.
     */
    private static array $view_permission_codes = [
        AIUsageLog::PERMISSION_VIEW,
        AIPrompt::PERMISSION_EDIT,
    ];

    # LeftAndMain::canView() requires ALL codes in this list (not any), so it cannot express "usage OR prompts";
    # canView() below does that. This code is what the menu/permission UI shows for the section.
    private static string $required_permission_codes = AIUsageLog::PERMISSION_VIEW;

    # The log is written by AIUsageGuard only; importing rows would forge cost history
    public $showImportForm = false;

    /**
     * Open to members holding either AI permission (or full CMS access / ADMIN); each tab's records check
     * their own permission in canView(), and the usage summary is only rendered for AI_VIEW_USAGE.
     */
    public function canView($member = null)
    {
        $member = $member ?: Security::getCurrentUser();
        if (!$member) {
            return false;
        }
        # An array means ANY of these (Permission::checkMember, 'any'); ADMIN is implied
        # The codes are config since 2026-12-01 (view_permission_codes); a module that adds a tab adds its code there
        $codes = array_values(array_filter((array) static::config()->get('view_permission_codes'), 'is_string'));
        return Permission::checkMember($member, array_merge(['CMS_ACCESS_LeftAndMain'], $codes));
    }

    public function getEditForm($id = null, $fields = null)
    {
        $form = parent::getEditForm($id, $fields);
        if ($this->modelClass !== AIUsageLog::class || !AIUsageLog::singleton()->canView()) {
            return $form;
        }
        $form->Fields()->unshift(LiteralField::create('AIUsageSummary', $this->summaryHtml()));
        return $form;
    }

    private function summaryHtml(): string
    {
        $rows = AIUsageReport::singleton()->rows();
        $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);

        # Labels come from _t() (lang/*.yml) with literal keys, so the i18n text collector finds them; escaped like
        # the data, since a translation is text, not markup
        $html = '<h3>' . $e(_t(__CLASS__ . '.SUMMARY_HEADING', 'Monthly usage')) . ' <small>('
            . $e(_t(__CLASS__ . '.SUMMARY_NOTE', 'estimated cost in euros at list prices per model family; the invoice uses the provider\'s own figures'))
            . ')</small></h3>';
        if (!$rows) {
            return $html . '<p class="message notice">' . $e(_t(__CLASS__ . '.SUMMARY_EMPTY', 'No AI calls logged in the last 12 months.')) . '</p>';
        }

        $n = fn(int $v) => number_format($v, 0, ',', '.');
        $headers = [
            _t(__CLASS__ . '.COL_MONTH', 'Month'),
            _t(__CLASS__ . '.COL_FEATURE', 'Feature'),
            _t(__CLASS__ . '.COL_CALLS', 'Calls'),
            _t(__CLASS__ . '.COL_ERRORS', 'Errors'),
            _t(__CLASS__ . '.COL_REFUSED', 'Refused'),
            _t(__CLASS__ . '.COL_INPUT_TOKENS', 'Input tokens'),
            _t(__CLASS__ . '.COL_OUTPUT_TOKENS', 'Output tokens'),
            _t(__CLASS__ . '.COL_CACHE', 'Cache read / write'),
            _t(__CLASS__ . '.COL_MODELS', 'Model(s)'),
            _t(__CLASS__ . '.COL_COST', 'Estimated cost (€)'),
            _t(__CLASS__ . '.COL_CAP', 'Cap (€)'),
        ];
        $html .= '<table class="table table-sm"><thead><tr><th>' . implode('</th><th>', array_map($e, $headers))
            . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $html .= '<tr>'
                . '<td>' . $e($r['Month']) . '</td>'
                . '<td>' . $e($r['Label']) . '</td>'
                . '<td>' . $r['Calls'] . '</td>'
                . '<td>' . $r['Errors'] . '</td>'
                . '<td>' . $r['Refused'] . '</td>'
                . '<td>' . $n($r['InputTokens']) . '</td>'
                . '<td>' . $n($r['OutputTokens']) . '</td>'
                . '<td>' . $n($r['CacheReadTokens']) . ' / ' . $n($r['CacheWriteTokens']) . '</td>'
                . '<td>' . $e($r['Models']) . '</td>'
                . '<td>' . number_format($r['Estimate'], 2, ',', '.') . '</td>'
                . '<td>' . ($r['Cap'] === null ? '-' : number_format($r['Cap'], 2, ',', '.'))
                # A shared cap: the group's spend counts, so this row's estimate alone can be well below it
                . ($r['CapGroup'] ? ' (' . $e(_t(__CLASS__ . '.CAP_SHARED', 'shared: {group}', ['group' => $r['CapGroup']])) . ')' : '')
                . ($r['CapHit'] ? ' <strong>(' . $e(_t(__CLASS__ . '.CAP_REACHED', 'reached')) . ')</strong>' : '') . '</td>'
                . '</tr>';
        }
        return $html . '</tbody></table>';
    }
}

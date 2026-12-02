<?php

namespace Restruct\AI\Model;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Permission;
use SilverStripe\Security\PermissionProvider;

/**
 * One AI call (or one refused call): which feature, which model, how many tokens. No money: invoicing works
 * from the provider's own figures; the cap estimates coarsely from these tokens (AIUsageGuard).
 *
 * Deliberately holds NO prompt or response text and no member id: the log exists for cost reporting and the
 * monthly cap, and prompts can carry personal data. Rows are written by AIUsageGuard only; never edited.
 *
 * @property string $Feature
 * @property string $Provider
 * @property string $Model
 * @property int $InputTokens
 * @property int $OutputTokens
 * @property int $CacheReadTokens
 * @property int $CacheWriteTokens
 * @property int $CacheWrite1hTokens
 * @property string $Status
 * @property string $ErrorClass
 * @property int $DurationMs
 * @property string $StopReason
 * @property bool $Retry
 * @property string|null $RequestKey
 *
 * @api read-only for callers; written by AIUsageGuard
 */
class AIUsageLog extends DataObject implements PermissionProvider
{
    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';
    # Never sent: cap reached or a configuration error found before the request
    public const STATUS_REFUSED = 'refused';
    # Sent and answered, but cut off at the output limit (stop_reason max_tokens, OpenAI finish_reason length): the
    # tokens were billed, the reply may hold no text at all (a thinking model can spend the whole budget thinking)
    public const STATUS_TRUNCATED = 'truncated';

    public const PERMISSION_VIEW = 'AI_VIEW_USAGE';

    private static string $table_name = 'AIUsageLog';

    private static string $singular_name = 'AI call';

    private static string $plural_name = 'AI calls';

    private static array $db = [
        'Feature' => 'Varchar(100)',
        'Provider' => 'Varchar(20)',
        # The resolved model id the provider reports back (or the requested one when no answer came)
        'Model' => 'Varchar(100)',
        'InputTokens' => 'Int',
        'OutputTokens' => 'Int',
        # Anthropic prompt caching; OpenAI reports cached input inside prompt_tokens, so these stay 0 there
        # (since 2026-11-25 the OpenAI cached part IS logged as CacheReadTokens, AIResponse::normaliseUsage();
        # OpenAI reports no cache writes, so CacheWriteTokens stays 0 there)
        'CacheReadTokens' => 'Int',
        'CacheWriteTokens' => 'Int',
        # Since 1.1.0: the part of CacheWriteTokens written with the 1h TTL (priced at 2x the input rate instead of
        # 1.25x); 0 on rows written before, which were all 5-minute writes or none
        'CacheWrite1hTokens' => 'Int',
        # 'truncated' since 2026-11-27 (seen in production: a Haiku 5.5 answer spent all of max_tokens on thinking and was logged ok)
        'Status' => "Enum('ok,error,refused,truncated', 'ok')",
        'ErrorClass' => 'Varchar(255)',
        'DurationMs' => 'Int',
        # Why the provider stopped, as it reports it (Anthropic stop_reason, OpenAI finish_reason); NULL on rows written
        # before 2026-11-27, on errors and on refusals (no reply)
        'StopReason' => 'Varchar(40)',
        # A second attempt of the same call (e.g. a consumer's retry after a cut-off reply): counts toward
        # the cap as any call, flagged so a report can tell retries from questions
        'Retry' => 'Boolean',
        # The caller's own key for the request this call belonged to (AIUsageGuard::withRequestKey(), sendRequest()'s
        # request_key), so a consumer can link its records to their calls without this table naming the consumer's
        # model (instead of a per-consumer foreign key, 2026-12-01). NULL when none was passed,
        # and on every row written before that date (no data migration)
        'RequestKey' => 'Varchar(64)',
    ];

    private static array $indexes = [
        # The cap check sums one feature's cost since the start of the month on every call
        'FeatureCreated' => ['type' => 'index', 'columns' => ['Feature', 'Created']],
        # Linking from a consumer's record to its calls looks rows up by key
        'RequestKey' => true,
    ];

    private static string $default_sort = 'Created DESC, ID DESC';

    # Names only: summaryFields() then takes each column's label from fieldLabels(), i.e. from lang/*.yml
    private static array $summary_fields = [
        'Created',
        'Feature',
        'Model',
        'InputTokens',
        'OutputTokens',
        'CacheReadTokens',
        'CacheWriteTokens',
        'Status',
        'StopReason',
        'Retry.Nice',
        'ErrorClass',
    ];

    private static array $searchable_fields = ['Feature', 'Model', 'Status'];

    /**
     * Translatable labels, under the framework's own db_<Field> keys for the db fields (the defaults here, where
     * the label is not just the field name), plus the summary columns that are no db field of this class.
     */
    public function fieldLabels($includerelations = true)
    {
        $labels = parent::fieldLabels($includerelations);
        $labels['InputTokens'] = _t(__CLASS__ . '.db_InputTokens', 'Input tokens');
        $labels['OutputTokens'] = _t(__CLASS__ . '.db_OutputTokens', 'Output tokens');
        $labels['CacheReadTokens'] = _t(__CLASS__ . '.db_CacheReadTokens', 'Cache read');
        $labels['CacheWriteTokens'] = _t(__CLASS__ . '.db_CacheWriteTokens', 'Cache write');
        $labels['CacheWrite1hTokens'] = _t(__CLASS__ . '.db_CacheWrite1hTokens', 'Cache write (1h)');
        $labels['ErrorClass'] = _t(__CLASS__ . '.db_ErrorClass', 'Error');
        $labels['DurationMs'] = _t(__CLASS__ . '.db_DurationMs', 'Duration (ms)');
        $labels['StopReason'] = _t(__CLASS__ . '.db_StopReason', 'Stop reason');
        $labels['RequestKey'] = _t(__CLASS__ . '.db_RequestKey', 'Request key');
        $labels['Created'] = _t(__CLASS__ . '.Created', 'When');
        # The summary column shows Retry as Yes/No; same label as the field
        $labels['Retry.Nice'] = $labels['Retry'];
        return $labels;
    }

    public function canView($member = null)
    {
        return Permission::check(self::PERMISSION_VIEW, 'any', $member);
    }

    public function canEdit($member = null)
    {
        return false;
    }

    public function canDelete($member = null)
    {
        return false;
    }

    public function canCreate($member = null, $context = [])
    {
        return false;
    }

    public function providePermissions()
    {
        return [
            self::PERMISSION_VIEW => [
                'name' => _t(__CLASS__ . '.PERMISSION_VIEW', 'View AI usage and cost'),
                # Same text as the other AI permissions: the CMS groups permissions by this string
                'category' => _t(__CLASS__ . '.PERMISSION_CATEGORY', 'AI'),
            ],
        ];
    }
}

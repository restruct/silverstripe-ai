<?php

namespace Restruct\AI\Usage;

use Restruct\AI\Exception\AIBudgetExceededException;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLSelect;

/**
 * Per month x feature: calls, errors, refused calls, tokens (input, output, cache read/write), model(s), the
 * estimated cost in euros (what the cap acts on), the cap, and whether it was hit. Not the invoice: that is priced
 * from the provider's own usage report per API key. "Project" is the site the report is read on.
 */
class AIUsageReport
{
    use Injectable;

    /**
     * @return array<int, array{Month: string, Feature: string, Label: string, Calls: int, Errors: int, Refused: int,
     *     InputTokens: int, OutputTokens: int, CacheReadTokens: int, CacheWriteTokens: int, Models: string,
     *     Estimate: float, Cap: ?float, CapHit: bool}> newest month first, then by feature
     */
    public function rows(int $months = 12): array
    {
        $now = DBDatetime::now()->getTimestamp();
        $since = date('Y-m-01 00:00:00', strtotime('first day of this month -' . max(0, $months - 1) . ' months', $now));
        # The connector's own date formatting: a string function on the datetime column (SUBSTRING) is not
        # portable - PostgreSQL stores it as timestamp and has no implicit cast to text (verifier, 2026-11-03)
        $month = DB::get_conn()->formattedDatetimeClause('"Created"', '%Y-%m');

        # Grouped down to the model, because the estimate's rate depends on it; folded per feature below
        $query = SQLSelect::create()
            ->setFrom('"AIUsageLog"')
            ->setSelect([
                'Month' => $month,
                'Feature' => '"Feature"',
                'Model' => '"Model"',
                'Calls' => "SUM(CASE WHEN \"Status\" <> 'refused' THEN 1 ELSE 0 END)",
                'Errors' => "SUM(CASE WHEN \"Status\" = 'error' THEN 1 ELSE 0 END)",
                'Refused' => "SUM(CASE WHEN \"Status\" = 'refused' THEN 1 ELSE 0 END)",
                # A literal, not a placeholder: SQLSelect cannot bind parameters inside the SELECT list
                'BudgetRefused' => 'SUM(CASE WHEN "ErrorClass" = ' . Convert::raw2sql(AIBudgetExceededException::class, true) . ' THEN 1 ELSE 0 END)',
                'InputTokens' => 'SUM("InputTokens")',
                'OutputTokens' => 'SUM("OutputTokens")',
                'CacheReadTokens' => 'SUM("CacheReadTokens")',
                'CacheWriteTokens' => 'SUM("CacheWriteTokens")',
                # Since 1.1.0: the 1h-TTL share of the writes, priced at 2x (not shown as a column of its own)
                'CacheWrite1hTokens' => 'SUM("CacheWrite1hTokens")',
                'LongPrompt' => AIUsageGuard::singleton()->longPromptSql(),
            ])
            ->addWhere(['"Created" >= ?' => $since])
            # Also per prompt-size tier: the rate depends on each call's own prompt size
            ->setGroupBy([$month, '"Feature"', '"Model"', AIUsageGuard::singleton()->longPromptSql()]);

        $guard = AIUsageGuard::singleton();
        $byKey = [];
        foreach ($query->execute() as $row) {
            $key = $row['Month'] . '|' . $row['Feature'];
            $r = &$byKey[$key];
            $r ??= [
                'Month' => (string) $row['Month'],
                'Feature' => (string) $row['Feature'],
                'Label' => $guard->labelFor((string) $row['Feature']),
                'Calls' => 0, 'Errors' => 0, 'Refused' => 0, 'BudgetRefused' => 0,
                'InputTokens' => 0, 'OutputTokens' => 0, 'CacheReadTokens' => 0, 'CacheWriteTokens' => 0,
                'Models' => [], 'Estimate' => 0.0,
            ];
            foreach (['Calls', 'Errors', 'Refused', 'BudgetRefused', 'InputTokens', 'OutputTokens', 'CacheReadTokens', 'CacheWriteTokens'] as $f) {
                $r[$f] += (int) $row[$f];
            }
            if ((int) $row['Calls'] > 0) {
                # A refused-only row names the model that was asked for, not one that ran
                $r['Models'][] = (string) $row['Model'];
            }
            $r['Estimate'] += $guard->estimate((string) $row['Model'], (int) $row['InputTokens'], (int) $row['OutputTokens'], (int) $row['CacheReadTokens'], (int) $row['CacheWriteTokens'], (bool) $row['LongPrompt'], (int) $row['CacheWrite1hTokens']);
            unset($r);
        }

        $rows = [];
        foreach ($byKey as $r) {
            sort($r['Models']);
            $r['Models'] = implode(', ', array_unique($r['Models']));
            $r['Estimate'] = round($r['Estimate'], 2);
            # The cap as configured NOW; a past month may have run under another value
            $r['Cap'] = $guard->capFor($r['Feature']);
            # A shared cap is spent by its whole group, not by this row alone
            $r['CapGroup'] = $guard->capGroupFor($r['Feature']);
            $r['CapHit'] = $r['BudgetRefused'] > 0;
            unset($r['BudgetRefused']);
            $rows[] = $r;
        }
        usort($rows, fn($a, $b) => [$b['Month'], $a['Feature']] <=> [$a['Month'], $b['Feature']]);
        return $rows;
    }
}

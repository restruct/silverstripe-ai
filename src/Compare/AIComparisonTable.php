<?php

namespace Restruct\AI\Compare;

/**
 * The results of one or more AIContentAnalyzer::compareVariants() runs as a table: rows() for code (a CMS list, a
 * GridField via ArrayList, a CSV), toMarkdown() for a terminal or an issue, outputs() for diffing the replies.
 *
 * One run per input: add('input label', $results) for each content the variants ran over (N inputs x M variants),
 * or fromResults($results) for a single input. Holds no state beyond the results it was given.
 *
 * @api
 */
final class AIComparisonTable
{
    /**
     * Columns of toMarkdown(), in order: row key => header.
     */
    public const COLUMNS = [
        'input' => 'input',
        'variant' => 'variant',
        'model' => 'model',
        'ok' => 'ok',
        'latency_ms' => 'ms',
        'tokens_in' => 'in',
        'tokens_out' => 'out',
        'cost' => 'EUR',
        'stop_reason' => 'stop',
        'proposals' => 'items',
        'error' => 'error',
    ];

    /**
     * @var array<string, array<string, array>> input label => compareVariants() results
     */
    private array $sets = [];

    public static function fromResults(array $results, string $input = ''): self
    {
        return (new self())->add($input, $results);
    }

    /**
     * Add the results of one compareVariants() run; a second run under the same label replaces the first.
     */
    public function add(string $input, array $results): self
    {
        $this->sets[$input] = $results;
        return $this;
    }

    /**
     * @return array<string, array<string, array>> input label => results, as added
     */
    public function results(): array
    {
        return $this->sets;
    }

    /**
     * One flat row per input x variant, with plain scalar values (ArrayList/GridField and CSV friendly).
     * ok: 'yes', 'no', 'refused', or 'dry-run' (an estimate, nothing sent); tokens_in counts cached input too, since
     * it is what the prompt cost to read; cost is estimated euros (an upper bound in a dry run).
     *
     * @return array<int, array<string, scalar|null>>
     */
    public function rows(): array
    {
        $rows = [];
        foreach ($this->sets as $input => $results) {
            foreach ($results as $label => $r) {
                $usage = (array) ($r['usage'] ?? []);
                $rows[] = [
                    'input' => (string) $input,
                    'variant' => (string) ($r['variant'] ?? $label),
                    'provider' => (string) ($r['provider'] ?? ''),
                    'model' => (string) ($r['model'] ?? ''),
                    'ok' => $this->status($r),
                    'latency_ms' => isset($r['latency_ms']) ? (int) $r['latency_ms'] : null,
                    'tokens_in' => (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0) + (int) ($usage['cache_creation_input_tokens'] ?? 0),
                    'tokens_out' => (int) ($usage['output_tokens'] ?? 0),
                    'cost' => round((float) ($r['cost'] ?? 0), 6),
                    'stop_reason' => (string) ($r['stop_reason'] ?? ''),
                    'truncated' => (bool) ($r['truncated'] ?? false),
                    'proposals' => count((array) ($r['proposals'] ?? [])),
                    'error' => (string) ($r['error'] ?? ''),
                ];
            }
        }
        return $rows;
    }

    /**
     * Sums over every row: calls (rows that were sent), tokens in/out and estimated euros.
     *
     * @return array{rows: int, failed: int, tokens_in: int, tokens_out: int, cost: float}
     */
    public function totals(): array
    {
        $rows = $this->rows();
        return [
            'rows' => count($rows),
            'failed' => count(array_filter($rows, fn($row) => !in_array($row['ok'], ['yes', 'dry-run'], true))),
            'tokens_in' => array_sum(array_column($rows, 'tokens_in')),
            'tokens_out' => array_sum(array_column($rows, 'tokens_out')),
            'cost' => round(array_sum(array_column($rows, 'cost')), 6),
        ];
    }

    /**
     * A Markdown table, padded so it also reads as plain text in a terminal. The input column is left out when there
     * is one input. With $withOutput, each variant's reply follows the table in its own fenced block
     * (outputs()), for eyeballing prompt differences.
     */
    public function toMarkdown(bool $withOutput = false): string
    {
        $columns = self::COLUMNS;
        if (count($this->sets) <= 1) {
            unset($columns['input']);
        }
        $cells = [array_values($columns)];
        foreach ($this->rows() as $row) {
            $line = [];
            foreach (array_keys($columns) as $key) {
                $line[] = $this->cell($key, $row);
            }
            $cells[] = $line;
        }

        $widths = [];
        foreach ($cells as $line) {
            foreach ($line as $i => $cell) {
                $widths[$i] = max($widths[$i] ?? 3, mb_strlen($cell));
            }
        }
        $format = fn(array $line) => '| ' . implode(' | ', array_map(
            fn($cell, $i) => $cell . str_repeat(' ', $widths[$i] - mb_strlen($cell)),
            $line,
            array_keys($line)
        )) . ' |';

        $out = [$format($cells[0]), '|' . implode('|', array_map(fn($w) => str_repeat('-', $w + 2), $widths)) . '|'];
        foreach (array_slice($cells, 1) as $line) {
            $out[] = $format($line);
        }
        $totals = $this->totals();
        $out[] = '';
        $out[] = sprintf(
            '%d variant run(s), %d not ok, %d tokens in, %d out, estimated EUR %.4f',
            $totals['rows'],
            $totals['failed'],
            $totals['tokens_in'],
            $totals['tokens_out'],
            $totals['cost']
        );

        if ($withOutput) {
            foreach ($this->outputs() as $name => $text) {
                $out[] = '';
                $out[] = '### ' . $name;
                $out[] = '';
                # A fence longer than any backtick run in the reply, so a reply holding ``` cannot close it early
                $fence = str_repeat('`', max(3, $this->longestBacktickRun($text) + 1));
                $out[] = $fence;
                $out[] = $text;
                $out[] = $fence;
            }
        }
        return implode("\n", $out) . "\n";
    }

    /**
     * Each variant's reply, normalised for diffing: JSON (also inside a ```json fence) re-encoded pretty-printed with
     * stable formatting, other text trimmed. Keyed "<input> / <variant>" (just the variant for one unnamed input).
     *
     * @return array<string, string>
     */
    public function outputs(): array
    {
        $outputs = [];
        foreach ($this->sets as $input => $results) {
            foreach ($results as $label => $r) {
                $name = ($input === '' && count($this->sets) === 1) ? (string) $label : $input . ' / ' . $label;
                $outputs[$name] = self::normaliseOutput((string) ($r['raw'] ?? ''));
            }
        }
        return $outputs;
    }

    /**
     * A reply as diff-friendly text: valid JSON pretty-printed (unescaped unicode and slashes), else trimmed as is.
     */
    public static function normaliseOutput(string $raw): string
    {
        $text = trim($raw);
        $unfenced = trim((string) preg_replace(['/^```(?:json)?\s*/i', '/\s*```$/'], '', $text));
        $decoded = json_decode($unfenced, true);
        if (is_array($decoded)) {
            return (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return $text;
    }

    private function status(array $r): string
    {
        if (!empty($r['estimated'])) {
            return 'dry-run';
        }
        if (!empty($r['refused'])) {
            return 'refused';
        }
        return !empty($r['success']) ? 'yes' : 'no';
    }

    private function cell(string $key, array $row): string
    {
        $value = match ($key) {
            'latency_ms' => $row['latency_ms'] === null ? '' : (string) $row['latency_ms'],
            'cost' => sprintf('%.5f', $row['cost']),
            # A cut-off reply is marked in the stop column, where its reason is
            'stop_reason' => $row['stop_reason'] . ($row['truncated'] ? ' (cut)' : ''),
            'error' => mb_strimwidth($row['error'], 0, 80, '...'),
            default => (string) $row[$key],
        };
        # One line per row, and a pipe in a model id or error must not split the cell
        return str_replace('|', '\|', trim((string) preg_replace('/\s+/', ' ', $value)));
    }

    private function longestBacktickRun(string $text): int
    {
        preg_match_all('/`+/', $text, $m);
        return $m[0] ? max(array_map('strlen', $m[0])) : 0;
    }
}

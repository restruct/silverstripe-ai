<?php

namespace Restruct\AI\Tests\Compare;

use Restruct\AI\Compare\AIComparisonTable;
use SilverStripe\Dev\SapphireTest;

/**
 * AIComparisonTable (2026-12-01): rows for code, a padded Markdown table, diff-friendly outputs. Pure, no calls.
 */
class AIComparisonTableTest extends SapphireTest
{
    private function variantResult(string $variant, array $overrides = []): array
    {
        return $overrides + [
            'variant' => $variant,
            'provider' => 'anthropic',
            'model' => 'claude-test-' . $variant,
            'success' => true,
            'proposals' => [['n' => 1], ['n' => 2]],
            'raw' => '```json' . "\n" . '{"b":1,"a":"é/x"}' . "\n" . '```',
            'error' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 50, 'cache_creation_input_tokens' => 0, 'reasoning_tokens' => 0],
            'cost' => 0.00012,
            'latency_ms' => 812,
            'stop_reason' => 'end_turn',
            'truncated' => false,
            'refused' => false,
            'estimated' => false,
        ];
    }

    public function testRowsAreFlatScalars(): void
    {
        $table = AIComparisonTable::fromResults([
            'a' => $this->variantResult('a'),
            'b' => $this->variantResult('b', ['success' => false, 'refused' => true, 'error' => 'cap', 'proposals' => [], 'latency_ms' => null]),
        ]);

        $rows = $table->rows();
        $this->assertCount(2, $rows);
        $this->assertSame('yes', $rows[0]['ok']);
        $this->assertSame(150, $rows[0]['tokens_in'], 'cached input counts as input read');
        $this->assertSame(20, $rows[0]['tokens_out']);
        $this->assertSame(2, $rows[0]['proposals']);
        $this->assertSame('refused', $rows[1]['ok']);
        $this->assertNull($rows[1]['latency_ms']);
        foreach ($rows as $row) {
            foreach ($row as $value) {
                $this->assertTrue($value === null || is_scalar($value));
            }
        }
        $this->assertSame(['rows' => 2, 'failed' => 1, 'tokens_in' => 300, 'tokens_out' => 40, 'cost' => 0.00024], $table->totals());
    }

    public function testMarkdownTableIsAlignedAndEscaped(): void
    {
        $markdown = AIComparisonTable::fromResults([
            'a' => $this->variantResult('a', ['stop_reason' => 'max_tokens', 'truncated' => true]),
            'b|x' => $this->variantResult('b|x', ['success' => false, 'error' => "line one\nline | two"]),
        ])->toMarkdown();

        $lines = explode("\n", trim($markdown));
        $this->assertStringStartsWith('| variant', $lines[0]);
        $this->assertStringNotContainsString('| input', $lines[0], 'one input: no input column');
        $this->assertMatchesRegularExpression('/^\|-+\|/', $lines[1]);
        # Padded: every table line has the same width
        $this->assertSame(mb_strlen($lines[0]), mb_strlen($lines[2]));
        $this->assertSame(mb_strlen($lines[0]), mb_strlen($lines[3]));
        $this->assertStringContainsString('max_tokens (cut)', $lines[2]);
        $this->assertStringContainsString('b\|x', $lines[3]);
        $this->assertStringContainsString('line one line \| two', $lines[3]);
        $this->assertStringContainsString('0.00012', $lines[2]);
        $this->assertStringContainsString('2 variant run(s), 1 not ok', $markdown);
    }

    public function testSeveralInputsGetAnInputColumnAndOutputsAreNormalised(): void
    {
        $table = (new AIComparisonTable())
            ->add('doc-1', ['a' => $this->variantResult('a')])
            ->add('doc-2', ['a' => $this->variantResult('a', ['raw' => "  plain text reply \n"])]);

        $this->assertStringStartsWith('| input', $table->toMarkdown());
        $outputs = $table->outputs();
        $this->assertSame(['doc-1 / a', 'doc-2 / a'], array_keys($outputs));
        $this->assertSame("{\n    \"b\": 1,\n    \"a\": \"é/x\"\n}", $outputs['doc-1 / a'], 'fenced JSON pretty-printed, unicode and slashes unescaped');
        $this->assertSame('plain text reply', $outputs['doc-2 / a']);

        $withOutput = $table->toMarkdown(true);
        $this->assertStringContainsString("### doc-2 / a\n\n```\nplain text reply\n```", $withOutput);
    }

    public function testDryRunRowsAreMarked(): void
    {
        $rows = AIComparisonTable::fromResults(['a' => $this->variantResult('a', ['estimated' => true])])->rows();
        $this->assertSame('dry-run', $rows[0]['ok']);
    }

    public function testFenceOutgrowsBackticksInTheReply(): void
    {
        $markdown = AIComparisonTable::fromResults(['a' => $this->variantResult('a', ['raw' => "has ``` inside"])])->toMarkdown(true);
        $this->assertStringContainsString("````\nhas ``` inside\n````", $markdown);
    }
}

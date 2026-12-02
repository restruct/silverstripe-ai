<?php

namespace Restruct\AI\Tests\Stub;

use Psr\Log\AbstractLogger;
use SilverStripe\Dev\TestOnly;

/**
 * Collects log records so a test can assert what was logged at which level.
 */
class TestLogger extends AbstractLogger implements TestOnly
{
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message];
    }

    public function messagesAt(string $level): array
    {
        return array_column(array_filter($this->records, fn($r) => $r['level'] === $level), 'message');
    }
}

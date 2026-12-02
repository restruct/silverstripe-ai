<?php

namespace Restruct\AI\Tests\Stub;

use Restruct\AI\Job\AbstractAIJob;
use SilverStripe\Dev\TestOnly;

class TestAIJob extends AbstractAIJob implements TestOnly
{
    /** @var callable|null */
    public $step = null;

    public mixed $result = 'unset';

    public function getTitle()
    {
        return 'Test AI job';
    }

    public function process()
    {
        $this->result = $this->runAI($this->step);
        $this->isComplete = true;
    }

    public function getMessagesForTest(): array
    {
        return (array) $this->messages;
    }
}

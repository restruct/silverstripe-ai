<?php

namespace Restruct\AI\Tests\Job;

use Restruct\AI\Exception\AIBudgetExceededException;
use Restruct\AI\Exception\AIDisabledException;
use Restruct\AI\Exception\AIProviderException;
use Restruct\AI\Tests\Stub\TestAIJob;
use SilverStripe\Dev\SapphireTest;
use Symbiote\QueuedJobs\Services\QueuedJob;

class AbstractAIJobTest extends SapphireTest
{
    protected $usesDatabase = false;

    public function testJobTypeDefaultsToQueuedAndIsConfigurable(): void
    {
        $this->assertSame(QueuedJob::QUEUED, (new TestAIJob())->getJobType());
        TestAIJob::config()->set('job_type', QueuedJob::IMMEDIATE);
        $this->assertSame(QueuedJob::IMMEDIATE, (new TestAIJob())->getJobType());
    }

    public function testResultIsReturned(): void
    {
        $job = new TestAIJob();
        $job->step = fn() => 'answer';
        $job->process();
        $this->assertSame('answer', $job->result);
    }

    public function testRefusalsCompleteTheJobWithAMessage(): void
    {
        foreach ([new AIBudgetExceededException('over cap'), new AIDisabledException('off')] as $e) {
            $job = new TestAIJob();
            $job->step = fn() => throw $e;
            $job->process();
            $this->assertNull($job->result);
            $this->assertTrue($job->jobFinished());
            $this->assertStringContainsString('[WARNING] ' . $e->getMessage(), implode("\n", $job->getMessagesForTest()));
        }
    }

    public function testOtherErrorsAreRethrown(): void
    {
        $job = new TestAIJob();
        $job->step = fn() => throw new AIProviderException('HTTP 500');
        $this->expectException(AIProviderException::class);
        $job->process();
    }
}

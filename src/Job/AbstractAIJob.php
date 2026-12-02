<?php

namespace Restruct\AI\Job;

use Restruct\AI\Exception\AIBudgetExceededException;
use Restruct\AI\Exception\AIDisabledException;
use SilverStripe\Core\Config\Configurable;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJob;

/**
 * Optional base for a queued job that makes AI calls.
 *
 * - Queue type is config (`job_type`), so a consumer whose result must be ready soon sets IMMEDIATE in YAML
 *   without overriding getJobType(). The QueuedJob constants are strings: IMMEDIATE = '1', QUEUED = '2',
 *   LARGE = '3'. IMMEDIATE only picks the faster runner; it is not synchronous.
 * - runAI() turns "AI is off" and "cap reached" into a completed job with a message: retrying cannot help
 *   until someone changes config, so the job should not sit in Broken. Every other error is rethrown and
 *   fails the job as usual.
 * - No retry or requeue loop here: requeueing at the tail of process() is a known queuedjobs trap.
 *
 * @api
 */
abstract class AbstractAIJob extends AbstractQueuedJob
{
    use Configurable;

    private static string $job_type = QueuedJob::QUEUED;

    public function getJobType()
    {
        return (string) static::config()->get('job_type');
    }

    /**
     * Run one AI step. Returns the callable's result, or null when the call was refused (disabled / over cap).
     *
     * @api for subclasses
     */
    protected function runAI(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (AIBudgetExceededException | AIDisabledException $e) {
            $this->addMessage($e->getMessage(), 'WARNING');
            $this->isComplete = true;
            return null;
        }
    }
}

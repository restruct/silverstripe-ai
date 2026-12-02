<?php

namespace Restruct\AI\Exception;

/**
 * Base of every exception this module throws for a failed or refused AI call.
 *
 * Extends \RuntimeException on purpose: consumers written against the earlier in-project copies catch plain
 * \Exception around their AI calls, and a cap hit must land in that same catch so the consumer's own fallback
 * (e.g. "leave it for a human") runs unchanged.
 */
class AIException extends \RuntimeException
{
}

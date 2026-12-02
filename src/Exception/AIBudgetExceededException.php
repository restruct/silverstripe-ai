<?php

namespace Restruct\AI\Exception;

/**
 * The feature reached its monthly cost cap; thrown BEFORE the request is sent, so nothing is spent.
 */
class AIBudgetExceededException extends AIException
{
}

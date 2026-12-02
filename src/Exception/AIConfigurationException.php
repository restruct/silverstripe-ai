<?php

namespace Restruct\AI\Exception;

/**
 * A setup error found at call time: a feature key too long to log, or a capped feature whose usage log cannot be
 * read (fail closed: refuse rather than spend uncounted).
 */
class AIConfigurationException extends AIException
{
}

<?php

namespace Restruct\AI\Dev;

/**
 * Called by CliBootstrap after the kernel is booted and before a bin/ script's task runs. Register an implementation
 * under CliBootstrap.boot_hooks; check $script to act only for the scripts it is meant for (2026-12-02).
 *
 * @api
 */
interface CliBootHook
{
    /**
     * @param string $script the script's name as it passes it to CliBootstrap::run(), e.g. 'ai-compare'
     */
    public function onCliBoot(string $script): void;
}

<?php

/**
 * Compare prompts, models and providers for one analyzer, from the command line (SS5 and SS6). Run from the
 * project root:
 *
 *   php vendor/restruct/silverstripe-ai/bin/ai-compare.php --analyzer='App\AI\TicketClassifier' \
 *       --file=samples/ticket-1.md --variants=app/ai-variants.yml --dry-run
 *   php vendor/restruct/silverstripe-ai/bin/ai-compare.php --analyzer='App\AI\TicketClassifier' --page=12 \
 *       --variant='haiku=anthropic/auto:haiku' --variant='sonnet=anthropic/auto:sonnet?effort=low' --max-eur=0.05
 *   more options: --text=... --context='{"code":"X1"}' --json[=file] --output --outputs-dir=dir --flush
 *
 * Exit code 0 = every variant ok, 1 = a variant failed or was refused, 2 = usage, access or boot error.
 *
 * A script and not a BuildTask: one BuildTask class cannot serve both SS5 and SS6 (see docs/en/comparing.md).
 * Restruct\AI\Dev\CliBootstrap finds and boots the project the way a web request would; this script runs
 * Restruct\AI\Compare\AIComparisonTask, which holds the logic and the option list. Command line only: it lives under
 * vendor/, outside the webroot, and refuses any other SAPI.
 */

# Required by path: no autoloader exists yet, finding it is CliBootstrap's job
require_once __DIR__ . '/../src/Dev/CliBootstrap.php';

use Restruct\AI\Compare\AIComparisonTask;
use Restruct\AI\Dev\CliBootstrap;

CliBootstrap::requireCli();

$options = getopt('', [
    'analyzer:', 'file:', 'page:', 'text:', 'variants:', 'variant:', 'context:',
    'max-eur:', 'dry-run', 'json::', 'output', 'outputs-dir:', 'flush', 'help',
]);
if (isset($options['help']) || $options === []) {
    fwrite(STDOUT, "php vendor/restruct/silverstripe-ai/bin/ai-compare.php --analyzer=FQCN (--file=path | --page=ID | --text=...)...\n"
        . "    (--variants=file.yml|json | --variant='label=provider/model?key=value')... (--max-eur=0.05 | --dry-run)\n"
        . "    [--context=JSON|file] [--json[=file]] [--output] [--outputs-dir=dir] [--flush]\n");
    exit(isset($options['help']) ? 0 : CliBootstrap::EXIT_ERROR);
}

# Relative paths are the user's, relative to where the command was typed: made absolute before the bootstrap
# changes into the project root. --context is a path only when such a file exists (it may be inline JSON); --json
# without a value is false and stays false.
$options = CliBootstrap::absolutePaths($options, ['file', 'variants', 'outputs-dir', 'json'], (string) getcwd(), ['context']);

exit(CliBootstrap::run('ai-compare', __DIR__, fn() => AIComparisonTask::singleton()->run($options), isset($options['flush'])));

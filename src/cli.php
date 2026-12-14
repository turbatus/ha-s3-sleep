<?php

declare(strict_types=1);

/**
 * CLI entry point used by the supervisor, the WebGUI and administrators.
 */

use HaS3Sleep\Cli;

require __DIR__ . '/include/bootstrap.php';

exit(Cli::main($argv));

<?php

declare(strict_types=1);

/*
 * Rector: automated upgrades to the PHP that everything runs (8.4). Nothing runs it automatically,
 * and it isn't part of the tests. See what it would change, then apply it to the files you choose:
 *
 *   docker exec rs_machine includes/vendor/bin/rector process --dry-run
 *   docker exec rs_machine includes/vendor/bin/rector process src/SomeClass.php
 *
 * includes/ isn't ours (it's richmondsunlight.com's), so it's never processed.
 */

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/cron',
        __DIR__ . '/utilities',
        __DIR__ . '/deploy',
    ])
    ->withSkip([
        __DIR__ . '/deploy/tests/data',
    ])
    ->withPhpSets(php84: true);

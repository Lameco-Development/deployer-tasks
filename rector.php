<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
    ])
    // Runs on the deploy host's PHP (7.4 and later), not on the PHP 8.4 that runs Deployer.
    ->withSkip([
        __DIR__ . '/src/host-probe.php',
    ])
    // uncomment to reach your current PHP version
    ->withPhpSets()
    ->withComposerBased()
    ->withTypeCoverageLevel(0)
    ->withDeadCodeLevel(0)
    ->withCodeQualityLevel(0);

<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

return (new Configuration())
    ->disableComposerAutoloadPathScan()
    ->setFileExtensions(['php'])
    // The package is optional and is checked for in AmpTransport when a file is uploaded by its path.
    ->ignoreErrorsOnPackage('amphp/file', [ErrorType::DEV_DEPENDENCY_IN_PROD])
    ->addPathToScan(__DIR__ . '/src', isDev: false)
    ->addPathToScan(__DIR__ . '/tests', isDev: true);

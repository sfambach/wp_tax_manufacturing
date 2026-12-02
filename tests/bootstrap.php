<?php declare(strict_types=1);

/**
 * The core run and the checks without WordPress find the modeller's classes (DecimalText, R1/D-1501): from the dev install
 * (`require-dev`) where there is one, otherwise from the modeller checked out beside this repository — a vendor without the
 * modeller is no reason for «Class not found».
 */

$loader = require dirname(__DIR__) . '/vendor/autoload.php';

// Asked of the prefixes, not by class_exists(): a miss would stay cached in the loader and the fallback would never be asked.
if (! isset($loader->getPrefixesPsr4()['Taxmod\\Core\\'])) {
    $modeller = dirname(__DIR__, 2) . '/wp-taxonomy-modeler/src/';
    $loader->addPsr4('Taxmod\\Core\\', $modeller . 'Core/');
    $loader->addPsr4('Taxmod\\WordPress\\', $modeller . 'WordPress/');
}

return $loader;

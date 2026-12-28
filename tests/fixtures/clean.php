<?php declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

(new DG\ComposerCleaner\Cleaner(new Composer\IO\NullIO, new Composer\Util\Filesystem))->clean($argv[1]);

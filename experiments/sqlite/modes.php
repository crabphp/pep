<?php

declare(strict_types=1);

// Inside the disposable app of check.py. Compare all modes in tests/support.php.
require __DIR__ . '/../../src/autoload.php';

$compiler = Pep\Compiler::ofFile('driver.pep');
foreach ([[0, false, true], [0, false, false], [0, true, true], [1, false, true], [2, false, true], [2, true, true]] as $index => [$checking, $copyAll, $optimize]) {
    $image = $compiler->with($checking, $copyAll, $optimize)->compile();
    if (!is_string($image)) {
        throw new RuntimeException($image[0]->getMessage());
    }
    file_put_contents("mode{$index}", $image);
    chmod("mode{$index}", 0700);
}

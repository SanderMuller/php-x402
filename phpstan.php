<?php declare(strict_types=1);

use SanderMuller\PhpstanPreset\Preset;

return Preset::package()
    // simplito/elliptic-php and bn-php ship without PHPDoc types.
    ->withParameters([
        'stubFiles' => ['.phpstan/stubs/elliptic-php.stub.php'],
    ])
    ->withExcludePaths([
        '.phpstan/stubs/*',
    ])
    // PHPUnit marks AssertionFailedError @internal, and X402\Testing\FakeFacilitator
    // reports through it.
    ->withIgnoredError(identifier: 'classConstant.internalClass', paths: ['tests/Unit/Testing/*'])
    ->build();

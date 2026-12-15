<?php declare(strict_types=1);

use Pest\Rector\Rules\SimplifyToLiteralBooleanRector;
use SanderMuller\RectorPreset\Preset;

// sandermuller/rector-preset configures paths, cache, sets and skips. Add only your
// own rules and skips. withPaths() and withCache() replace the preset's values;
// turn a prepared set off with a preset parameter. See
// vendor/sandermuller/rector-preset/README.md.
//
// carbon is off: orchestra/testbench installs nesbot/carbon, and the set would put
// Carbon calls in src/, where only the PSR packages are required.
return Preset::package(carbon: false)
    ->withPhpSets(php84: true)
    ->withSkip([
        // Turns toBe('') into toBeEmpty(), which also accepts '0'. The tests pin wire
        // values, so they name the exact one.
        SimplifyToLiteralBooleanRector::class,
    ]);

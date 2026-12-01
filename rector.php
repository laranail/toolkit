<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Set\ValueObject\LevelSetList;
use Rector\Php83\Rector\ClassConst\AddTypeToConstRector;
use Rector\Php71\Rector\TryCatch\MultiExceptionCatchRector;
use Rector\Php84\Rector\MethodCall\NewMethodCallWithoutParenthesesRector;

/**
 * Floor guard: pin to the PHP 8.4 set (the toolkit floor is ^8.4.1 via
 * laranail/console) so no newer-only syntax slips below the floor. Deliberately
 * NOT enabling the codeQuality / typeDeclarations / deadCode prepared sets — on
 * reviewed code they rewrite intentional, clearer constructs for no behavioural
 * gain (and conflict with Pint / PHPStan / the PSR-12 sniff).
 */
return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withSkip([
        __DIR__ . '/tests/Fixtures',
        // AddOverrideAttributeToOverriddenMethodsRector was skipped here until Rector 2.9
        // deleted the rule. Rector validates every skip() entry and exits 1 on one that
        // names no existing class, so the entry had to go rather than stay as dead config.
        // Nothing is unskipped by removing it: the rule no longer ships, so it cannot run.
        // Typed `const array` trips the PSR-12 sniff tokenizer on this toolchain.
        AddTypeToConstRector::class,
        // Merging separate catches makes PHPStan flag the intentional first as dead.
        MultiExceptionCatchRector::class,
        // Keep the explicit `(new X())->y()` form — the parens-less PHP 8.4 syntax
        // is harder to read and we standardise on the wrapped form across the package.
        NewMethodCallWithoutParenthesesRector::class,
    ])
    ->withSets([
        LevelSetList::UP_TO_PHP_84,
    ]);

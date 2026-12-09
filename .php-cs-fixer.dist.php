<?php

declare(strict_types=1);

$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/tests'])
    ->append([__FILE__]);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS2.0' => true,
        // As in the NewsMAN PHP SDK, which must run on PHP 7.4.
        'trailing_comma_in_multiline' => ['elements' => ['arrays']],
        'declare_strict_types' => true,
        'no_unused_imports' => true,
        'ordered_imports' => true,
        'single_quote' => true,
        'array_syntax' => ['syntax' => 'short'],
        'native_function_invocation' => false,
    ])
    ->setFinder($finder);

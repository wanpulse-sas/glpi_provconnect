<?php

// GLPI now uses PHP-CS-Fixer/PER; its older PHPCS package is abandoned.
// Keep the syntax compatible with the advertised GLPI/PHP versions.
return (new PhpCsFixer\Config())
    ->setRules([
        '@PER-CS3x0' => true,
        'fully_qualified_strict_types' => ['import_symbols' => true],
        'ordered_imports' => ['imports_order' => ['class', 'const', 'function']],
        'no_unused_imports' => true,
        'phpdoc_scalar' => true,
        'phpdoc_types' => true,
        'new_expression_parentheses' => false,
        // Trailing commas in parameter and closure use lists require PHP 8.0.
        'trailing_comma_in_multiline' => ['elements' => ['arrays', 'arguments']],
    ])
    ->setFinder((new PhpCsFixer\Finder())->in([__DIR__ . '/provconnect', __DIR__ . '/tests', __DIR__ . '/tools']));

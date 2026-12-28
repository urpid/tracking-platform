<?php

declare(strict_types=1);

$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/source/src', __DIR__ . '/tests', __DIR__ . '/tools'])
    ->exclude('_artifacts')
    ->notPath('fixtures/config/runtime.test.php')
    ->notPath('fixtures/config/database.php')
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setRules(['@PER-CS2.0' => true, 'declare_strict_types' => true])
    ->setRiskyAllowed(true)
    ->setFinder($finder);

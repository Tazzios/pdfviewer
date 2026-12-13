<?php

$finder = PhpCsFixer\Finder::create()
    ->in([
        __DIR__ . '/content_plugin',
        __DIR__ . '/editor_button',
        __DIR__ . '/tests',
    ])
    ->exclude('pdfjs')
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setRules(['@PSR12' => true])
    ->setFinder($finder);

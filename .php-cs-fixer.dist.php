<?php

return (new PhpCsFixer\Config())
    ->setRules(['@Symfony' => true, '@Symfony:risky' => true, 'php_unit_test_case_static_method_calls' => ['call_type' => 'this']])
    ->setRiskyAllowed(true)
    ->setFinder((new PhpCsFixer\Finder())->in([__DIR__.'/src', __DIR__.'/tests'])->append([__DIR__.'/bin/json2php', __FILE__]))
;

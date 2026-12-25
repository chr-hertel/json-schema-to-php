<?php

namespace Hertel\JsonSchemaToPhp\Extension;

use Hertel\JsonSchemaToPhp\Generator\ClassCode;
use Hertel\JsonSchemaToPhp\Generator\ClassGenerator;
use Hertel\JsonSchemaToPhp\Model\Definition;

/**
 * Changes the code of a class before it is printed.
 */
interface ClassExtensionInterface
{
    public function extend(ClassCode $code, Definition $definition, ClassGenerator $generator): void;
}

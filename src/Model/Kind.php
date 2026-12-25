<?php

namespace Hertel\JsonSchemaToPhp\Model;

/**
 * @internal
 */
enum Kind: string
{
    case Object = 'class';
    case Enum = 'enum';
    case Union = 'interface';
}

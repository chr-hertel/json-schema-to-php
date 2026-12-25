<?php

namespace Hertel\JsonSchemaToPhp\Diff;

/**
 * @internal
 */
enum Impact: string
{
    /** Code that uses the generated classes can stop working. */
    case Breaking = 'breaking';

    /** A hand-written counterpart of the schema has to be looked at. */
    case Manual = 'manual';

    /** Something was added, or admits more than before. */
    case Additive = 'additive';

    /** Only descriptions changed. */
    case Documentation = 'documentation';
}

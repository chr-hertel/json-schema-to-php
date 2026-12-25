<?php

namespace Hertel\JsonSchemaToPhp\Extension;

use Hertel\JsonSchemaToPhp\Schema\Document;

/**
 * Changes the definitions of one revision before the revisions are merged.
 */
interface SchemaTransformerInterface
{
    public function transform(Document $document): Document;
}

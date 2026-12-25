<?php

namespace Hertel\JsonSchemaToPhp\Config;

use Hertel\JsonSchemaToPhp\Ast\Type;

final class PropertyOptions
{
    /**
     * @param string|null                        $name        the name in PHP, by default the camel-cased JSON name
     * @param Type|null                          $type        replaces the type the schema gives the property
     * @param string|int|float|bool|array{}|null $default     the value of an optional property that is not given, instead of `null`; for an enum, the value of a case
     * @param bool                               $omitDefault leaves the property out of the JSON if it has its default
     * @param bool|null                          $required    overrules the schema
     * @param string|null                        $normalize   static method, usually of a trait, the constructor passes the value through
     * @param string|null                        $hydrate     static method, usually of a trait, that turns the raw value into the argument
     * @param string|null                        $description text that follows the one of the schema
     */
    public function __construct(
        public readonly ?string $name = null,
        public readonly ?Type $type = null,
        public readonly string|int|float|bool|array|null $default = null,
        public readonly ?bool $required = null,
        public readonly bool $omitDefault = false,
        public readonly ?string $normalize = null,
        public readonly ?string $hydrate = null,
        public readonly ?string $description = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use UAMSWeb\Aether\Schema\Fieldtypes\SchemaType as SchemaTypeFieldtype;

/**
 * Ensures a chained schema_type value either ends on a leaf (no further drill-down)
 * or sets chain_complete after the stop sentinel when further options exist.
 */
final readonly class ChainedSchemaTypeComplete implements ValidationRule
{
    public function __construct(
        private SchemaTypeFieldtype $fieldtype
    ) {}

    /**
     * Run the validation rule.
     */
    public function validate(
        string $attribute,
        mixed $value,
        Closure $fail
    ): void {
        if ($this->fieldtype->chainedDrilldownResolvedForRequired($value)) {
            return;
        }

        $fail(__('aether-schema::validation.schema_type.chained_incomplete'));
    }
}

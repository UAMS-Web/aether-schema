<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Tags;

use Statamic\Fields\LabeledValue;
use Statamic\Fields\Value;
use Statamic\Fields\Values;
use Statamic\Tags\Parameters;
use Statamic\Tags\Tags;

/**
 * Antlers tag: emit an entry's medical code rows as JSON-LD `MedicalCode` nodes
 * for the `code` property.
 *
 * The rows come from the `uamsweb_schema.medical_code` replicator, which the
 * clinical condition, area of expertise and clinical service blueprints import
 * as `schema_code` or `schema_medical_code`. Each row becomes one node carrying
 * `codingSystem`, `codeValue`, `name` and `url`. A value left empty is omitted
 * from its node, a row with no value at all is skipped, and a disabled row is
 * skipped. The stored coding-system option key (`ICD-10-CM-code`) is replaced by
 * the system's name (`ICD-10-CM`); a key outside the list is emitted as stored.
 *
 * Parameters:
 *   - codes: the bound value of the entry's medical code replicator
 *
 * Output is empty, so the property is omitted, when no row yields a node.
 *
 * Example:
 *   {{ schema_medical_codes :codes="schema_code" }}
 *
 * @property Parameters $params
 */
class SchemaMedicalCodes extends Tags
{
    /**
     * Registered Antlers handle `{{ schema_medical_codes }}`.
     *
     * @var string
     */
    protected static $handle = 'schema_medical_codes';

    /**
     * Stored `codingsystem` option key => the coding system's name.
     *
     * @var array<string, string>
     */
    private const array CODING_SYSTEM_NAMES = [
        // The name equals the stored key, and an unlisted key is emitted as stored, so removing this entry gives the same output
        // @pest-mutate-ignore: RemoveArrayItem
        'DiseasesDB' => 'DiseasesDB',
        'ICD-10-CM-code' => 'ICD-10-CM',
        'ICD-10-PCS-code' => 'ICD-10-PCS',
        'ICD-11-code' => 'ICD-11',
        'ICHI-procedure-code' => 'ICHI',
        'ICPC-2-ID' => 'ICPC-2',
        'ICPC-3-ID' => 'ICPC-3',
        'MeSH-descriptor-ID' => 'MeSH',
        'SNOMED-CT-ID' => 'SNOMED-CT',
        'RxNorm-ID' => 'RxNorm',
    ];

    /**
     * Row field handle => `MedicalCode` property, in emit order.
     *
     * @var array<string, string>
     */
    private const array ROW_PROPERTIES = [
        'codingsystem' => 'codingSystem',
        'codevalue' => 'codeValue',
        'name' => 'name',
        'url' => 'url',
    ];

    /**
     * Build the JSON array of `MedicalCode` nodes.
     *
     * @return string JSON array, or an empty string when no row yields a node
     */
    public function index(): string
    {
        // Accumulate one node per row that carries at least one value
        $nodes = [];

        // Walk each enabled replicator row
        foreach ($this->rows($this->params->get('codes')) as $row) {
            // Build the row's node
            $node = $this->nodeFromRow($row);

            // Keep the node only when the row carried a value
            if ($node !== null) {
                // Append the MedicalCode node
                $nodes[] = $node;
            }
        }

        // Emit nothing when no row yielded a node
        if ($nodes === []) {
            // Return an empty string to omit the property
            return '';
        }

        // Serialize the nodes for JSON-LD embedding; invalid UTF-8 in an entered value is
        // substituted rather than failing the page
        return json_encode(
            $nodes,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /**
     * Normalize the bound replicator value into its enabled rows.
     *
     * @param  mixed  $raw  A `Value` over the rows, or the rows themselves
     * @return array<int, mixed>
     */
    private function rows(mixed $raw): array
    {
        // Unwrap a Statamic field value
        if ($raw instanceof Value) {
            // Read the augmented rows
            $raw = $raw->value();
        }

        // The replicator augments to a list of rows
        if (! \is_array($raw)) {
            // Return no rows when the shape is unexpected
            return [];
        }

        // Drop rows switched off in the editor; augmentation already drops them, a raw
        // array does not
        // The caller only iterates the rows, so their keys do not change the output
        // @pest-mutate-ignore: UnwrapArrayValues
        return array_values(array_filter(
            $raw,
            static fn (mixed $row): bool => ! \is_array($row) || ($row['enabled'] ?? true) !== false
        ));
    }

    /**
     * Build one `MedicalCode` node from a row, or null when every value is empty.
     *
     * @param  mixed  $row  A `Values` set or a plain row array
     * @return array<string, string>|null
     */
    private function nodeFromRow(mixed $row): ?array
    {
        // Only a set or an array carries the row fields
        // Any other row reads as no field below and is skipped by the empty-properties check, so this guard gives the same output
        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $row instanceof Values && ! \is_array($row)) {
            // Skip a row of any other shape
            // @pest-mutate-ignore: RemoveEarlyReturn
            return null;
        }

        // Collect the row's non-empty values in emit order
        $properties = [];

        // Read each row field into its MedicalCode property
        foreach (self::ROW_PROPERTIES as $handle => $property) {
            // Resolve the field to a clean string, or null when empty
            $value = $this->scalarValue($row[$handle] ?? null);

            // Leave an empty value out of the node
            if ($value === null) {
                // Move to the next field
                continue;
            }

            // Name the coding system rather than emitting its stored option key
            $properties[$property] = $property === 'codingSystem'
                ? (self::CODING_SYSTEM_NAMES[$value] ?? $value)
                : $value;
        }

        // Skip a row with no value at all
        if ($properties === []) {
            // Return null so the row emits nothing
            return null;
        }

        return ['@type' => 'MedicalCode', ...$properties];
    }

    /**
     * Coerce a bound value to a clean non-empty string, or null.
     */
    private function scalarValue(mixed $raw): ?string
    {
        // Unwrap a Statamic field value
        if ($raw instanceof Value) {
            // Read the inner value for coercion
            $raw = $raw->value();
        }

        // Unwrap an augmented select option to its stored key
        if ($raw instanceof LabeledValue) {
            // Read the option key
            $raw = $raw->value();
        }

        // Reject non-scalar values
        if (! \is_scalar($raw)) {
            // Return null when there is nothing to coerce
            return null;
        }

        // Strip any markup and trim surrounding whitespace (defense in depth)
        $clean = trim(strip_tags((string) $raw));

        // Return the cleaned value when non-empty
        return $clean === '' ? null : $clean;
    }
}

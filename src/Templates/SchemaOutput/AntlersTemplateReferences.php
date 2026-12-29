<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Data;
use Statamic\Facades\Parse;
use Statamic\Fields\Field;
use UAMSWeb\Aether\Schema\Support\RenderScopedMemo;
use UAMSWeb\Aether\Schema\Support\RequestAttributeMemo;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Reads which identifiers an Antlers template references, and uses that to fill missing
 * simple variables and to narrow the terms-like fields a template needs.
 */
class AntlersTemplateReferences
{
    /**
     * Request memo: compiled regex pattern strings for
     * {@see stripTermsLikeFieldPairBodiesForFillMissingAnalysis}.
     */
    private const string REQUEST_TERMS_LIKE_PAIR_STRIP_PATTERN_MEMO = '_app_schema_terms_like_pair_strip_pattern';

    /**
     * Collect probable Antlers identifiers (`{{ handle }}`, `{{ if handle }}`, …).
     *
     * @return array<string, true>
     */
    public function antlersTemplateReferencedIdentifierSet(string $template): array
    {
        /** @var array<string, true> $identifiers */
        $identifiers = [];

        /** @var list<string> $patterns */
        $patterns = [
            '/\{\{\s*([a-zA-Z_]\w*)\s*\}\}/',
            '/\{\{\s*([a-zA-Z_]\w*)\s*\|/',
            '/\{\{\s*\/\s*([a-zA-Z_]\w*)\s*\}\}/',
            '/\{\{\s*(?:if|unless)\s+([a-zA-Z_]\w*)\s*\}\}/',
            '/\{\{\s*(?:elseif|else_if)\s+([a-zA-Z_]\w*)\s*\}\}/',
        ];

        foreach ($patterns as $pattern) {
            if (
                preg_match_all(
                    $pattern,
                    $template,
                    $matches
                )
            ) {
                // Every pattern captures at least one character
                foreach ($matches[1] as $identifier) {
                    $identifiers[$identifier] = true;

                    unset($identifier);
                }
            }

            unset(
                $matches,
                $pattern
            );
        }

        // Drop the Antlers keywords the patterns also match
        return array_diff_key(
            $identifiers,
            array_flip([
                'true',
                'false',
                'null',
                'if',
                'elseif',
                'else_if',
                'else',
                'unless',
                'endif',
                'endunless',
            ])
        );
    }

    /**
     * Restrict merged hydration to terms-like handles referenced by this Antlers
     * snippet, avoiding blueprint-wide augment work when the merged context carries
     * many keys.
     *
     * Falls back to the full grouped map when extraction finds nothing (conservative).
     *
     * @param  array<string, list<Field>>  $groupedTermsLikeBlueprintFieldsByHandle
     * @return array<string, list<Field>>
     */
    public function filterGroupedTermsLikeBlueprintFieldsByAntlersTemplateReferences(
        array $groupedTermsLikeBlueprintFieldsByHandle,
        string $template
    ): array {
        // An identifier is never empty, and a template that names none of the
        // handles keeps them all below
        $referenced = $this->antlersTemplateReferencedIdentifierSet($template);

        /** @var array<string, list<Field>> $filtered */
        $filtered = [];

        foreach ($groupedTermsLikeBlueprintFieldsByHandle as $handle => $candidates) {
            if (isset($referenced[$handle])) {
                $filtered[$handle] = $candidates;
            }

            unset(
                $candidates,
                $handle
            );
        }

        if ($filtered === []) {
            return $groupedTermsLikeBlueprintFieldsByHandle;
        }

        return $filtered;
    }

    /**
     * Fill missing simple Antlers variables referenced by a template with null.
     *
     * This prevents unresolved simple variables (for example, {{ caption }}) from
     * falling back to ambient parse scope outside the explicitly provided context.
     * Branch tests (for example {{ if email }}) register the condition variable so
     * the parent scope is not used for that key.
     *
     * @param  string  $template  Antlers template string.
     * @param  array<string, mixed>  $context  Parse context.
     * @param  list<string>  $termsLikePairStripHandles  Nested terms-field tag handles to strip
     * @return array<string, mixed> Context with null placeholders for missing keys.
     */
    public function fillMissingSimpleTemplateVariablesWithNull(
        string $template,
        array $context,
        array $termsLikePairStripHandles = [],
    ): array {
        // Strip bodies of `schema_primary_related_taxonomy_term` tag pairs before
        // scanning for simple {{ handle }} tokens. Otherwise handles like `audience`
        // (present on the related term but absent on the parent entry) receive
        // `null` placeholders and shadow the term scope during Parse::template.
        $templateForVariableScan = $this->stripSchemaPrimaryRelatedTaxonomyTermPairBodiesForFillMissingAnalysis(
            $template
        );

        $templateForVariableScan = $this->stripTermsLikeFieldPairBodiesForFillMissingAnalysis(
            $templateForVariableScan,
            $termsLikePairStripHandles,
        );

        // Match piped simple variable names (for example: {{ caption | sanitize }}).
        preg_match_all(
            '/\{\{\s*([a-zA-Z_]\w*)\s*\|/',
            $templateForVariableScan,
            $pipeMatches
        );

        // Match direct simple variable names (for example: {{ caption }}).
        preg_match_all(
            '/\{\{\s*([a-zA-Z_]\w*)\s*\}\}/',
            $templateForVariableScan,
            $directMatches
        );

        // Match dot-path variable names and capture the root segment (for example:
        // first_name.text => first_name).
        preg_match_all(
            '/([a-zA-Z_]\w*)\.\w+/',
            $templateForVariableScan,
            $dotPathMatches
        );

        // Match schema relationship tag field-handle params (for example:
        // current_field="credentials|other" => credentials, other).
        preg_match_all(
            '/\b(?:current_field|secondary_field|tertiary_field|global_field)\s*=\s*["\']([^"\']+)["\']/',
            $templateForVariableScan,
            $fieldHandleParamMatches
        );

        // Match simple branch variables (for example: {{ if email }}, {{ unless fax }}).
        preg_match_all(
            '/\{\{\s*(?:if|elseif|unless)\s+(?:!\s*)?([a-zA-Z_]\w*)/',
            $templateForVariableScan,
            $conditionalMatches
        );

        // Track dot-path root variables so we can block nested fallback explicitly.
        // They are only searched, so repeats and gaps in the keys do not matter.
        $dotPathRoots = $dotPathMatches[1];

        // Expand pipe-delimited field-handle params into explicit placeholder keys.
        $fieldHandleParamVariables = [];

        // Walk each matched field-handle param value.
        foreach ($fieldHandleParamMatches[1] as $handlesRaw) {
            // Split on pipe so tag syntax like `foo|bar` yields two handles.
            $handles = array_map(
                trim(...),
                explode(
                    '|',
                    $handlesRaw
                )
            );

            // Merge each non-empty handle into the placeholder list.
            foreach ($handles as $handle) {
                if ($handle !== '') {
                    $fieldHandleParamVariables[] = $handle;
                }
            }

            // Unset loop locals to free memory.
            unset(
                $handle,
                $handles,
                $handlesRaw
            );
        }

        // Initialize reserved Antlers keywords that should not be treated as variables.
        $reservedKeywords = [
            'if',
            'elseif',
            'else',
            'unless',
            'switch',
            'case',
            'default',
            'true',
            'false',
            'null',
            'and',
            'or',
            'not',
        ];

        // Collect the matched variable names. A repeated name is handled the same way
        // each time, and the second pass finds the first pass's placeholder in place.
        $variableNames = array_merge(
            $pipeMatches[1],
            $directMatches[1],
            $dotPathRoots,
            $conditionalMatches[1],
            $fieldHandleParamVariables
        );

        // Resolve the current context entity once for field-handle safety checks.
        $contextEntity = null;
        $contextEntityId = data_get($context, 'id');
        if (\is_string($contextEntityId) && $contextEntityId !== '') {
            // Every template parse of one compose asks for the same context entity
            $contextEntity = RenderScopedMemo::remember(
                'context_entity',
                $contextEntityId,
                fn (): mixed => Data::find($contextEntityId)
            );
        }

        // Add placeholders only for variables missing from explicit context.
        foreach ($variableNames as $variableName) {
            // Check whether the matched token is a reserved keyword.
            // Reserved keywords are not numeric strings, so a loose comparison equals the strict one
            // @pest-mutate-ignore: TrueToFalse
            if (\in_array($variableName, $reservedKeywords, true)) {
                // Skip reserved tokens.
                continue;
            }

            // A numeric name can only come from the handle list itself, so a loose comparison finds the same entries as the strict one
            // @pest-mutate-ignore: TrueToFalse
            $isFieldHandleParam = \in_array($variableName, $fieldHandleParamVariables, true);

            // Prevent leaked relationship-field values from surviving into tag evaluation.
            // Terms-like blueprint handles (`organization`, `specialty`, etc.) frequently
            // exist only on merged replicator / tag overlay scope, not as top-level entry
            // fields, so do not coerce them to false when schema relationship param scans
            // mention the same handle name.
            if (
                $isFieldHandleParam
                && \array_key_exists($variableName, $context)
                && $contextEntity instanceof EntryModel
                && ! \in_array($variableName, $termsLikePairStripHandles, true)
            ) {
                // Read the entity's stored value for the field handle.
                $entityValue = $contextEntity->get($variableName);

                // Clear the context value when the entity does not define it.
                if (
                    in_array($entityValue, [null, [], ''], true)
                ) {
                    $context[$variableName] = false;
                }

                // Unset local variables to free up memory
                unset(
                    $entityValue
                );
            }

            // Check whether the variable name is missing from context.
            if (! \array_key_exists($variableName, $context)) {
                // Set missing dot-path roots to an empty string to block nested fallback
                // while staying safe for string modifiers like strip_tags.
                // Dot-path roots start with a letter, so no root is a numeric string and a loose comparison equals the strict one
                // @pest-mutate-ignore: TrueToFalse
                $isDotPathRoot = \in_array($variableName, $dotPathRoots, true);

                if ($isDotPathRoot) {
                    $context[$variableName] = '';
                } elseif ($isFieldHandleParam) {
                    // Set missing relationship-field handles to an empty list to block
                    // ambient fallback while remaining "no targets" for relationship tags.
                    $context[$variableName] = false;
                } else {
                    // Set missing simple variables to null to block ambient scope fallback.
                    $context[$variableName] = null;
                }
            }
        }

        // Unset local variables to free memory.
        unset(
            $conditionalMatches,
            $contextEntity,
            $contextEntityId,
            $directMatches,
            $fieldHandleParamMatches,
            $fieldHandleParamVariables,
            $dotPathMatches,
            $dotPathRoots,
            $isDotPathRoot,
            $isFieldHandleParam,
            $pipeMatches,
            $reservedKeywords,
            $variableName,
            $variableNames
        );

        // Return updated context.
        return $context;
    }

    /**
     * Remove `schema_primary_related_taxonomy_term` and
     * `schema_primary_related_taxonomy_term.<field>` tag-pair bodies so
     * {@see fillMissingSimpleTemplateVariablesWithNull} does not treat inner
     * `{{ handle }}` tokens as parent-scope variables.
     */
    private function stripSchemaPrimaryRelatedTaxonomyTermPairBodiesForFillMissingAnalysis(
        string $template
    ): string {
        $handle = preg_quote(SchemaOutputService::ANTLERS_SCHEMA_PRIMARY_RELATED_TAXONOMY_TERM, '/');

        // Strip `schema_primary_related_taxonomy_term.<field>` pairs, then plain
        // `schema_primary_related_taxonomy_term` pairs, so inner `{{ title }}`
        // tokens are not treated as parent-scope variables. A failed match scans
        // nothing.
        return (string) preg_replace(
            [
                '/\{\{\s*'.$handle.'\.([a-z0-9_]+)\s*\}\}.*?\{\{\s*\/\s*'.$handle.'\.\1\s*\}\}/s',
                '/\{\{\s*'.$handle.'\s*\}\}.*?\{\{\s*\/\s*'.$handle.'\s*\}\}/s',
            ],
            '',
            $template
        );
    }

    /**
     * Request-memoized regex for stripping one terms-like Antlers pair body (same
     * pattern repeated for many blueprint handles on large templates).
     */
    private function pairStripRegexPatternForTermsLikeHandle(string $termsHandle): string
    {
        if (
            ! preg_match(
                '/^[a-zA-Z_]\w*$/',
                $termsHandle
            )
        ) {
            return '';
        }

        /** @var string $pattern */
        $pattern = RequestAttributeMemo::remember(
            self::REQUEST_TERMS_LIKE_PAIR_STRIP_PATTERN_MEMO,
            $termsHandle,
            function () use ($termsHandle): string {
                $quotedHandle = preg_quote(
                    $termsHandle,
                    '/'
                );

                return '/\{\{\s*'.$quotedHandle.'\s*\}\}.*?\{\{\s*\/\s*'.$quotedHandle.'\s*\}\}/s';
            }
        );

        return $pattern;
    }

    /**
     * Remove bodies of `{{ terms_field }} … {{ /terms_field }}` pairs for terms-like
     * blueprint handles so inner variables (for example `schema_object` on taxonomy
     * terms) are not pre-filled on the parent context by
     * {@see fillMissingSimpleTemplateVariablesWithNull}.
     *
     * @param  list<string>  $termsLikePairStripHandles  Terms / terms_search_index field handles
     */
    private function stripTermsLikeFieldPairBodiesForFillMissingAnalysis(
        string $template,
        array $termsLikePairStripHandles
    ): string {
        $stripped = $template;

        foreach ($termsLikePairStripHandles as $termsHandle) {
            // An empty handle has no pattern either
            $pattern = $this->pairStripRegexPatternForTermsLikeHandle($termsHandle);

            if ($pattern === '') {
                unset($termsHandle);

                continue;
            }

            $stripped = (string) preg_replace(
                $pattern,
                '',
                $stripped
            );

            unset(
                $pattern,
                $termsHandle
            );
        }

        return $stripped;
    }
}

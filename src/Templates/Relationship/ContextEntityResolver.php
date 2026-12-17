<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Facades\Data;
use Statamic\Facades\Term;
use Statamic\Structures\Page;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;

/**
 * Resolves the entity a relationship tag reads from: the one on the Antlers context, or the
 * one the current request routes to.
 */
final class ContextEntityResolver
{
    /**
     * Resolve context `id` to an entry or term for schema evaluation.
     *
     * @param  array<string, mixed>  $context  Antlers context.
     * @return EntryContract|TermContract|null Resolved entry or term.
     */
    public function resolveContextEntity(
        array $context
    ): EntryContract|TermContract|null {
        // Read context id value when present
        $id = data_get($context, 'id');

        // Check if the id is not a string or is an empty string
        if (
            ! \is_string($id)
            || $id === ''
        ) {
            // Prefer explicit `entry` from merged schema Antlers context (flattened
            // `values()` does not always expose top-level `id`, but
            // buildTemplateContextForEntity sets `entry`) over route-bound defaults
            if (isset($context['entry']) && $context['entry'] instanceof EntryContract) {
                return $context['entry'];
            }

            // Return the context entity from the current request
            return $this->resolveContextEntityFromCurrentRequest();
        }

        // Resolve content record by id
        $data = Data::find($id);

        // Check if the data is an instance of EntryContract
        if ($data instanceof EntryContract) {
            // Return the data immediately (i.e., the data is an instance of EntryContract)
            return $data;
        }

        // Check if the data is an instance of LocalizedTerm
        if ($data instanceof LocalizedTerm) {
            // Get the term from the localized term
            $term = $data->term();

            // ---
            // Return the term if it is an instance of TaxonomyTerm, otherwise return null
            // (i.e., no term can be resolved)
            // ---
            // LocalizedTerm::term() always holds a concrete Term, so the check never fails.
            // @pest-mutate-ignore: InstanceOfToTrue
            return $term instanceof TaxonomyTerm ? $term : null;
        }

        // Check if the data is an instance of TaxonomyTerm
        if ($data instanceof TaxonomyTerm) {
            // Return the data immediately (i.e., the data is an instance of TaxonomyTerm)
            return $data;
        }

        // Fall back to current request entity
        return $this->resolveContextEntityFromCurrentRequest();
    }

    /**
     * Resolve current request context entity.
     *
     * @return EntryContract|TermContract|null Resolved entry/term, or null.
     */
    private function resolveContextEntityFromCurrentRequest(): EntryContract|TermContract|null
    {
        // Read route-bound data parameter
        $routeData = request()->route()?->parameter('data');

        // Check if the route data is an instance of EntryContract or TaxonomyTerm
        if (
            $routeData instanceof EntryContract
            || $routeData instanceof TaxonomyTerm
        ) {
            // ---
            // Return the route data immediately (i.e., the route data is an instance of
            // EntryContract or TaxonomyTerm)
            // ---
            return $routeData;
        }

        // Check if the route data is an instance of LocalizedTerm
        if ($routeData instanceof LocalizedTerm) {
            // Get the term from the localized term
            $term = $routeData->term();

            // ---
            // Return the term if it is an instance of TaxonomyTerm, otherwise return null
            // (i.e., no term can be resolved)
            // ---
            // LocalizedTerm::term() always holds a concrete Term, so the check never fails.
            // @pest-mutate-ignore: InstanceOfToTrue
            return $term instanceof TaxonomyTerm ? $term : null;
        }

        // Resolve content from current request URL
        $resolved = Data::findByRequestUrl(request()->url());

        // Check if the resolved data is an instance of Page
        if ($resolved instanceof Page) {
            // Find the entry by the page id
            $pageId = $resolved->id();
            $entry = Data::find(\is_scalar($pageId) ? (string) $pageId : '');

            // ---
            // Return the entry if it is an instance of EntryContract, otherwise return null
            // (i.e., no entry can be resolved)
            // ---
            return $entry instanceof EntryContract ? $entry : null;
        }

        // Check if the resolved data is an instance of EntryContract or TaxonomyTerm
        if (
            $resolved instanceof EntryContract
            || $resolved instanceof TaxonomyTerm
        ) {
            // ---
            // Return the resolved data immediately (i.e., the resolved data is an instance of
            // EntryContract or TaxonomyTerm)
            // ---
            return $resolved;
        }

        // Check if the resolved data is an instance of LocalizedTerm
        if ($resolved instanceof LocalizedTerm) {
            // Get the term from the localized term
            $term = $resolved->term();

            // ---
            // Return the term if it is an instance of TaxonomyTerm, otherwise return null
            // (i.e., no term can be resolved)
            // ---
            // LocalizedTerm::term() always holds a concrete Term, so the check never fails.
            // @pest-mutate-ignore: InstanceOfToTrue
            return $term instanceof TaxonomyTerm ? $term : null;
        }

        // Return null when request entity cannot be resolved
        return null;
    }
}

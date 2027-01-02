<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Illuminate\Support\Arr;
use Statamic\Assets\Asset;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Term;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Schema\Support\HostHandles;
use UAMSWeb\Aether\Schema\Support\SchemaObjectsCollection;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdFragmentAtId;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Resolves the canonical `@id` of an entry, term or asset target, including the path of a
 * term URL and the absolute URL of an asset.
 */
final class CanonicalIdResolver
{
    public function __construct(
        private readonly SchemaOutputService $schemaOutputService,
    ) {}

    /**
     * Find the schema object a target chooses in its own `schema_object` field.
     *
     * @param  mixed  $entity  Target entity.
     * @return EntryModel|null The first chosen entry of the schema objects collection, or null.
     */
    public function ownSchemaObject(
        mixed $entity
    ): ?EntryModel {
        // A term keeps its values on its localization
        if ($entity instanceof TaxonomyTerm) {
            $entity = $entity->inDefaultLocale();
        }

        if (! $entity instanceof EntryModel && ! $entity instanceof LocalizedTerm) {
            return null;
        }

        $id = Arr::first(Arr::wrap($entity->value('schema_object')));

        if (! \is_string($id) || $id === '') {
            return null;
        }

        $schemaObject = EntryFacade::find($id);

        return $schemaObject instanceof EntryModel
            && $schemaObject->collectionHandle() === SchemaObjectsCollection::handle()
                ? $schemaObject
                : null;
    }

    /**
     * Resolve canonical identifier string for an entity.
     *
     * @param  mixed  $entity  Target entity, absolute URL string, or null.
     * @return string|null Canonical id string, or null.
     */
    public function resolveCanonicalIdForEntity(
        mixed $entity
    ): ?string {
        // ---
        // Resolve canonical id for absolute URL strings (e.g. external embed URLs used as
        // row-level schema identity when no Asset/Entry target exists)
        // ---

        // Check if the entity is a non-empty string that validates as an absolute URL
        if (\is_string($entity)) {
            // Trim surrounding whitespace from the candidate URL string
            $trimmedUrl = trim($entity);

            // Check if the trimmed URL validates as a URL (the empty string does not)
            if (
                filter_var(
                    $trimmedUrl,
                    FILTER_VALIDATE_URL
                ) !== false
            ) {
                // Return the validated URL as the canonical JSON-LD @id
                return $trimmedUrl;
            }

            // Unset local variables to free memory
            unset(
                $trimmedUrl
            );
        }

        // ---
        // Resolve canonical id for assets using absolute URL fallback
        // ---

        // Check if the entity is an instance of Asset
        if ($entity instanceof Asset) {
            // Resolve the absolute asset URL
            return $this->resolveAbsoluteAssetUrl($entity);
        }

        // ---
        // Resolve canonical id for entries
        // ---

        // Check if the entity is an instance of the concrete Entry model
        if ($entity instanceof EntryModel) {
            // Read the entry absolute URL for JSON-LD @id
            $url = $entity->absoluteUrl();

            // Check if the URL is a string and not empty
            if (\is_string($url) && $url !== '') {
                // Return the URL immediately (i.e., the canonical id is found)
                return $url;
            }

            // Resolve the entry path URL when absolute URL is unavailable
            $url = $entity->url();

            // Check if the URL is a string and not empty
            if (\is_string($url) && $url !== '') {
                // Return the URL immediately (i.e., the canonical id is found)
                return $url;
            }

            // ---
            // A subject_matter entry has no route, so it has no URL and every subject would
            // share the template's @id, letting the tag's dedupe drop all but the first.
            // Give it the @id its taxonomy term had, from the term route
            // /subject-matter/{slug}, so published ids are unchanged
            // ---
            $slug = $entity->slug();

            // Check if the entry is a subject with a usable slug
            if (
                $entity->collectionHandle() === HostHandles::subjectMatterCollection()
                && \is_string($slug)
                && $slug !== ''
            ) {
                return $this->canonicalIdForTaxonomyTermUrl(
                    '/subject-matter/'.$slug
                );
            }

            // ---
            // A clinical specialization has no route for the same reason, and
            // one can sit beside subjects in the same `about` field, where a shared @id
            // would drop all but the first. Give it an @id from its slug in the same form.
            // ---

            // Check if the entry is a clinical specialization with a usable slug
            if (
                $entity->collectionHandle() === HostHandles::clinicalSpecializationsCollection()
                && \is_string($slug)
                && $slug !== ''
            ) {
                return $this->canonicalIdForTaxonomyTermUrl(
                    '/clinical-specializations/'.$slug
                );
            }
        }

        // Check if the entity is an EntryContract (e.g. test doubles)
        if ($entity instanceof EntryContract) {
            // Resolve absolute URL when callable (Mockery proxies may omit method_exists)
            if (\is_callable([$entity, 'absoluteUrl'])) {
                // Invoke absoluteUrl via callable to avoid contract API assumptions
                $url = $entity->absoluteUrl();

                // Check if the URL is a string and not empty
                if (\is_string($url) && $url !== '') {
                    // Return the URL immediately (i.e., the canonical id is found)
                    return $url;
                }
            }

            // Resolve the entry path URL when absolute URL is unavailable
            if (\is_callable([$entity, 'url'])) {
                // Invoke url via callable to avoid contract API assumptions
                $url = $entity->url();

                // Check if the URL is a string and not empty
                if (\is_string($url) && $url !== '') {
                    // Return the URL immediately (i.e., the canonical id is found)
                    return $url;
                }
            }
        }

        // ---
        // Resolve canonical id for entries without an address
        // ---

        // Such an entry would otherwise keep the id of its template, which every other
        // one built from that template has too
        if ($entity instanceof EntryModel) {
            return $this->canonicalIdForEntryWithoutAddress($entity);
        }

        // ---
        // Resolve canonical id for terms
        // ---

        // Check if the entity is an instance of TaxonomyTerm
        if ($entity instanceof TaxonomyTerm) {
            /** @var LocalizedTerm $localizedTerm */
            $localizedTerm = $entity->inDefaultLocale();
            // Resolve the localized URL
            $url = $localizedTerm->url();

            // Check if the URL is a string and not empty (the @id builder also returns null
            // for a blank URL)
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            if (
                \is_string($url)
                && $url !== ''
            ) {
                // Build @id as base URL + fragment (URL-safe Base64 of path)
                return $this->canonicalIdForTaxonomyTermUrl($url);
            }
        }

        // ---
        // Resolve canonical id for localized terms
        // ---

        // Check if the entity is an instance of LocalizedTerm
        if ($entity instanceof LocalizedTerm) {
            // Resolve the URL
            $url = $entity->url();

            // Check if the URL is a string and not empty (the @id builder also returns null
            // for a blank URL)
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            if (
                \is_string($url)
                && $url !== ''
            ) {
                // Build @id as base URL + fragment (URL-safe Base64 of path)
                return $this->canonicalIdForTaxonomyTermUrl($url);
            }
        }

        // Return null for entities without canonical URL identity
        return null;
    }

    /**
     * Build the `@id` of an entry that has no address: that of its own schema object, so
     * it matches the other references to it, or else one from its own entry id.
     *
     * @param  EntryModel  $entry  Entry without a URL.
     * @return string|null Canonical id, or null when the entry has no id.
     */
    private function canonicalIdForEntryWithoutAddress(
        EntryModel $entry
    ): ?string {
        $schemaObject = $this->ownSchemaObject($entry);

        if ($schemaObject instanceof EntryModel) {
            return $this->schemaOutputService->getCanonicalAtIdForSchemaEntry($schemaObject);
        }

        $id = $entry->id();

        if (! \is_string($id) || $id === '') {
            return null;
        }

        $appUrl = config('app.url');

        return rtrim(is_scalar($appUrl) ? (string) $appUrl : '', '/').'#'.$id;
    }

    /**
     * Build a taxonomy term JSON-LD @id: application base URL plus a fragment
     * whose value is URL-safe Base64 (no padding) of the term URL path.
     *
     * @param  string  $url  Term URL from Statamic (absolute, root-relative, etc.).
     * @return string|null Fragment URI or null when no path can be derived.
     */
    private function canonicalIdForTaxonomyTermUrl(
        string $url
    ): ?string {
        // Derive the leading-slash path segment used for encoding
        $path = $this->extractPathFromTermUrlForCanonicalId($url);

        // Check if the path is missing (a derived path is never empty)
        if ($path === null) {
            // Return null to signal no canonical id can be built
            return null;
        }

        // Build the canonical @id string (shared helper matches other fragment ids)
        $canonicalId = SchemaJsonLdFragmentAtId::atIdFromRootRelativePath($path);

        // Unset local variables to free memory
        unset($path);

        // Return stem + fragment identifier
        return $canonicalId;
    }

    /**
     * Extract the path portion of a term URL for canonical @id encoding.
     *
     * @param  string  $url  Raw term URL string.
     * @return string|null Path starting with `/`, or null when empty.
     */
    private function extractPathFromTermUrlForCanonicalId(
        string $url
    ): ?string {
        // Trim whitespace from the URL
        $trimmed = trim($url);

        // Check if nothing remains after trimming
        if ($trimmed === '') {
            // Return null when the URL is empty
            return null;
        }

        // Check for an absolute URL with scheme
        if (
            preg_match(
                '#^[a-z][a-z0-9+\-.]*://#i',
                $trimmed
            ) === 1
        ) {
            // Parse the path from the absolute URL (null when it has none)
            $path = parse_url(
                $trimmed,
                PHP_URL_PATH
            );

            // Check if a path was parsed
            if (\is_string($path)) {
                // Return the parsed path
                return $path;
            }

            // Treat missing path as site root
            return '/';
        }

        // Check for protocol-relative URL
        if (str_starts_with($trimmed, '//')) {
            // Parse path using a dummy scheme so parse_url can read the path
            // parse_url() reads the path of a protocol-relative URL without the scheme too.
            // @pest-mutate-ignore: ConcatRemoveLeft
            $path = parse_url(
                'https:'.$trimmed,
                PHP_URL_PATH
            );

            // Check if a path was parsed (null when it has none)
            if (\is_string($path)) {
                // Return the parsed path
                return $path;
            }

            // Treat missing path as site root
            return '/';
        }

        // Check for root-relative path
        if (str_starts_with($trimmed, '/')) {
            // Return the path as-is
            return $trimmed;
        }

        // Normalize other relative forms to a single leading slash
        return '/'.$trimmed;
    }

    /**
     * Resolve an asset absolute URL with relative URL fallback.
     *
     * @param  Asset  $asset  Target asset.
     * @return string|null Absolute or relative URL when available.
     */
    private function resolveAbsoluteAssetUrl(
        Asset $asset
    ): ?string {
        // ---
        // Prefer absolute URL when available
        // ---

        // Resolve the absolute URL
        $url = $asset->absoluteUrl();

        // Check if the URL is a string and not empty
        if (\is_string($url) && $url !== '') {
            // Return the URL immediately (i.e., the absolute URL is found)
            return $url;
        }

        // Fall back to relative URL
        $fallback = $asset->url();

        // Check if the fallback URL is not empty
        if ($fallback !== '') {
            // Return the fallback URL immediately (i.e., the fallback URL is found)
            return $fallback;
        }

        // Return null to signal no absolute or relative URL is found
        return null;
    }
}

<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Illuminate\Support\Facades\Cache;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Statamic;
use UAMSWeb\Aether\Schema\Support\RequestAttributeMemo;

/**
 * Builds the request memo keys for entities and objects, pinning each keyed object so its
 * identity cannot be recycled underneath a memo.
 */
class ObjectIdentityKeys
{
    /**
     * Request bag holding a live reference to every object an identity-keyed memo
     * is keyed on, so that id can never be recycled underneath it.
     *
     * `spl_object_id()` and `spl_object_hash()` are unique only among **live**
     * objects: PHP hands a freed object's id straight to the next allocation. A
     * memo keyed on one, with nothing keeping the object alive, therefore serves
     * the first entity's row to an unrelated second entity. The persisted output cache
     * had the same defect one layer over.
     *
     * Pinning here makes the collision impossible by construction rather than
     * detectable after the fact: while the pin is held the object cannot be freed,
     * so its id cannot be reissued, so no second object can produce the same key.
     * The bag is request-scoped, which is precisely the lifetime of the memos it
     * protects: both die with the request together.
     */
    private const string REQUEST_OBJECT_IDENTITY_PIN = '_app_schema_output_object_identity_pin';

    /**
     * Identity key for an object that cannot alias a recycled id.
     *
     * `spl_object_id()` is unique only among **live** objects, so a memo keyed on
     * a bare id serves one entity's row to another the moment the first is freed
     * and its id reissued. Pinning the object in a request-scoped bag keeps it
     * alive for exactly as long as any memo keyed on it can be read, which makes
     * the collision impossible rather than merely unlikely.
     *
     * When no request is bound, {@see RequestAttributeMemo::remember()} stores
     * nothing, but it also stores nothing for the memos this keys, so there is no
     * memo left to alias and the two stay consistent.
     *
     * @param  object  $subject  Object whose identity keys a request-scoped memo
     * @return string Memo key that is stable and collision-free for this request
     */
    public function pinnedObjectIdentityKey(object $subject): string
    {
        $identity = spl_object_id($subject);

        // Hold the reference. The return value is deliberately unused: the point
        // is the row this leaves behind in the request bag, not what it hands back.
        RequestAttributeMemo::remember(
            self::REQUEST_OBJECT_IDENTITY_PIN,
            (string) $identity,
            static fn (): object => $subject
        );

        return 'o'.$identity;
    }

    /**
     * Stable cache key for memoizing Antlers context bags per entity.
     *
     * @param  EntryContract|Term  $contextEntity  Source entry or term
     * @return string Cache key (entry id when available)
     */
    public function antlersEntityContextCacheKey(
        EntryContract|Term $contextEntity
    ): string {
        // Prefer Statamic id strings for stable cross-request semantics
        if (method_exists($contextEntity, 'id')) {
            try {
                $id = $contextEntity->id();

                if (\is_string($id) && $id !== '') {
                    return $id;
                }
            } catch (\Throwable) {
                // Partial test doubles may omit id(); fall back to object identity
            }
        }

        // Fall back to object identity when no id is exposed, PINNED so the id
        // cannot be recycled underneath this memo. Skipping the memo here
        // was the wrong fix: it exists to avoid a recompose on a path measured at
        // 12.5s versus 1.6s, and declining to cache suits a
        // persisted cache, not this one. See {@see REQUEST_OBJECT_IDENTITY_PIN} and
        // the reference-holding memo at
        // {@see memoizedHydrateRawTermSlugValueToAugmentedValue()}.
        return $this->pinnedObjectIdentityKey($contextEntity);
    }
}

<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;

/**
 * Chooses the schema template for a target, falling back to the cascade setting, and merges
 * a built template node with its target.
 */
final class TargetTemplateResolver
{
    public function __construct(
        private readonly SchemaTemplatesCascadeService $cascadeService,
        private readonly CanonicalIdResolver $canonicalIds,
        private readonly TargetTemplateContextBuilder $contextBuilder,
    ) {}

    /**
     * Resolve a schema template id for a target entity: its own schema object, or else
     * the cascade settings.
     *
     * @param  mixed  $target  Target entity.
     * @return string|null Resolved template id, or null.
     */
    public function resolveTemplateIdForTarget(
        mixed $target
    ): ?string {
        // A target that chooses a schema object is built from it
        $schemaObjectId = $this->canonicalIds->ownSchemaObject($target)?->id();

        if (\is_string($schemaObjectId) && $schemaObjectId !== '') {
            return $schemaObjectId;
        }

        // Resolve the target as entry or term when possible
        $entity = $this->contextBuilder->resolveTemplateContextEntityForTarget(
            $target,
            null
        );

        // Check if the entity is null (i.e., no entry/term context is available)
        if ($entity === null) {
            // Return null to signal no entry/term context is available
            return null;
        }

        // Resolve cascade settings for this entity
        $resolved = $this->cascadeService->resolve($entity);

        // Select main content template first, then fall back through other slots
        $candidates = [
            $resolved['main_content_entry'],
            $resolved['subject_entry'],
            $resolved['webpage_entry'],
            $resolved['website_entry'],
        ];

        // ---
        // Return first non-empty candidate string
        // ---

        // Loop through each candidate
        foreach ($candidates as $candidate) {
            // Check if the candidate is a string and not empty
            if (
                \is_string($candidate)
                && $candidate !== ''
            ) {
                // Return the candidate immediately (i.e., the template id is found)
                return $candidate;
            }
        }

        // Unset local variables to free memory
        unset(
            $candidates,
            $candidate,
            $entity,
            $resolved
        );

        // Return null to signal no template id is resolved
        return null;
    }

    /**
     * Merge a template node with canonical identity from a target entity.
     *
     * @param  array<string, mixed>  $baseNode  Template node.
     * @param  mixed  $target  Target entity.
     * @return array<string, mixed> Merged node.
     */
    public function mergeTemplateNodeWithTarget(
        array $baseNode,
        mixed $target
    ): array {
        // Start from the base template node
        $node = $baseNode;

        // Resolve canonical identity for this target
        $canonicalId = $this->canonicalIds->resolveCanonicalIdForEntity($target);

        // Check if the canonical id is a string and not empty
        if (
            \is_string($canonicalId)
            && (
                // resolveCanonicalIdForEntity() returns a non-empty string or null, never an empty string.
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                $canonicalId !== ''
            )
        ) {
            // Override the node @id with the canonical id
            $node['@id'] = $canonicalId;
        }

        // Return merged node
        return $node;
    }
}

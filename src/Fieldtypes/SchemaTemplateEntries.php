<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Fieldtypes;

use Statamic\Fieldtypes\Entries;
use UAMSWeb\Aether\Schema\Support\SchemaObjectsCollection;

/**
 * An `entries` field that picks schema templates.
 *
 * A blueprint file cannot read configuration, so the shipped blueprint names no
 * collection and this fieldtype supplies the configured one. A field that names
 * its own `collections` keeps them.
 *
 * Every path asks the fieldtype for its collections, including the picker's
 * filter request, which loads blueprints without firing a blueprint event.
 */
class SchemaTemplateEntries extends Entries
{
    /**
     * Whether the fieldtype is offered in the blueprint editor.
     *
     * @var bool
     */
    // A property default is no executable line, so coverage never sees it; the fieldtype test asserts selectable() is false
    // @pest-mutate-ignore: FalseToTrue
    protected $selectable = false;

    /**
     * The icon the blueprint editor shows, that of the `entries` fieldtype.
     *
     * @var string
     */
    protected $icon = 'fieldtype-entries';

    /**
     * The field's configuration, with the configured template collection when
     * the field names none.
     *
     * @param  ?string  $key  One key, or null for the whole configuration.
     * @param  mixed  $fallback  What to answer when the key has no value.
     */
    public function config(?string $key = null, $fallback = null): mixed
    {
        if ($key === 'collections') {
            return parent::config($key) ?: [SchemaObjectsCollection::handle()];
        }

        $config = parent::config($key, $fallback);

        if ($key === null && \is_array($config) && empty($config['collections'])) {
            $config['collections'] = [SchemaObjectsCollection::handle()];
        }

        return $config;
    }
}

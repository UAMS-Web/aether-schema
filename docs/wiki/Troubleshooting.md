One entry per symptom, as you meet it: the message or behavior, its cause, and the fix.

- [schema_ld_json prints nothing](#schema_ld_json-prints-nothing)
- [A tag in a schema template property renders nothing](#a-tag-in-a-schema-template-property-renders-nothing)

## schema_ld_json prints nothing

The page's source holds no JSON-LD script element.

**Cause:** schema output is off for the page, or no slot names a schema template entry. Output is off unless the site defaults, the section, the blueprint or the entry turns it on.

**Fix:** set `enabled: true` under `schema_templates` on the entry or in a level above it, and name a template entry in the defaults or in a tag parameter such as `main_content`.

## A tag in a schema template property renders nothing

The value is missing from the graph, and the log holds a warning that starts with:

```text
Runtime Access Violation:
```

**Cause:** Statamic parses that Antlers as user content, where only tags on the content allow list run. The add-on lists its own tags, except `schema_ld_json`, and its modifier. Version 0.5.0 left out fourteen tags, the alias `schema_object_tag` and the modifier `digital_source_type_value_schema`; update to a later version.

**Fix:** add any other tag the template needs to `statamic.antlers.allowedContentTags`, with `@default` kept in the list, and check that `statamic.antlers.guardedContentTags` does not block it.

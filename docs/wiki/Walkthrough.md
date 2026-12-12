By the end of this page a template on your site will print a schema.org `Country` object.

It assumes the add-on is installed (see [Installation (README)](https://github.com/UAMS-Web/aether-schema#installation)) in a Statamic site with an Antlers template you can edit.

## 1. Call the tag

Add this to a template:

```antlers
<script type="application/ld+json">{{ schema_country code="US" }}</script>
```

## 2. Read the page source

The script element holds a JSON object whose `@type` is `Country` and whose `name` is `United States of America`, with its ISO 3166-1 codes as identifiers.

**Note:** an unknown code prints nothing.

## Go further

- [Task guide](Task-guide.md): output a whole page's graph from a schema template.

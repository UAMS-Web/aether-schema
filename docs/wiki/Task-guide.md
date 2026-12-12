Output a page's JSON-LD graph from a schema template.

## Steps

1. Create a collection with the handle `schema_objects`, or name another in the `schema_objects_collection` setting.
2. Add an entry to it whose `schema` field holds the type and the properties of the node:

   ```yaml
   id: organization
   title: 'Organization template'
   schema:
     type: Organization
     properties:
       name: 'Example Clinic'
   ```

3. Turn schema output on in the page's entry:

   ```yaml
   schema_templates:
     enabled: true
   ```

4. Call the tag in the page's template, naming the template entry:

   ```antlers
   {{ schema_ld_json main_content="organization" }}
   ```

5. Load the page. Its source holds a `<script type="application/ld+json">` element with an `@graph` containing an `Organization` node named `Example Clinic`.

## Reference

- [Reference](Reference.md): the tags and settings this guide used.

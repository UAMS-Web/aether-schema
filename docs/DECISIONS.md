# Decision log

The canonical record of **why** this repository is the way it is: the reasoning and the **rejected alternatives** behind decisions that have closed. It is the guard against silently relitigating a settled decision.

**Consult it before acting.** Before proposing a change, reopening a question, or picking an approach, check here first: the path under consideration may already be a decided-and-recorded one, or an explicitly rejected one. If it is, follow the record (or make the case to revisit it); do not quietly re-decide.

**When a seam closes, record the verdict in both places.** Capture the *what*, *why* and rejected alternatives **here** (the cross-ticket index) **and** in the GitHub issue's `## Decision` section (the per-ticket record), keeping the two in sync. This file does not replace the issue tracker, which stays the system of record for a single ticket's status.

See the [`design-decision-forks`](../.claude/rules/design-decision-forks.md) rule for how a fork is surfaced and driven to resolution before its verdict lands here.

## How to add an entry

Oldest first, one entry per closed decision, so **a new entry is appended to the end of the file**. Keep it terse; the issue carries the depth. Each entry is preceded by exactly one blank line, which `.claude/skills/decision-log/scripts/check-decision-log-order.mjs` enforces along with the date order. The file is marked `merge=union` in `.gitattributes`, so two branches that each append an entry merge without a conflict.

```markdown
## YYYY-MM-DD: <short decision title> (<#issue or area>)

**Decision.** <what was decided, in a sentence or two>

**Why.** <the reasoning that settled it>

**Rejected.** <the alternatives considered, and why each lost>

**Companion.** <link to the GitHub issue holding the full reasoning>
```

---

## 2026-10-14: Started from the add-on template (repository setup)

**Decision.** This repository started from `UAMS-Web/statamic-addon-template`. It starts with the template's copy of the synced files, which gets no updates until the repository is added to the sync in `UAMS-Web/uams-claude-skills`. It has no `LICENSE`, and `composer.json` has no `license` field.

**Why.** The template is itself a sync target (`UAMS-Web/uams-claude-skills#466`), so "Use this template" copies what its last sync left, and the first sync of the new repository brings those copies up to date. The license waits on the general decision from UAMS legal in `UAMS-Web/uams-statamic#261`.

**Rejected.** Copying a license from an existing add-on: legal has not decided which license applies.

**Companion.** `UAMS-Web/uams-statamic#261`.

## 2026-12-05: A template repository skips the wiki currency check (#134)

**Decision.** `publish-wiki.yml` runs `check-wiki-current.mjs` before publishing, except where `github.event.repository.is_template` is true.

**Why.** The template's `docs/wiki/` pages are skeletons that hold placeholder text on purpose, so the check would fail every publish there. A generated repository is not a template, so its copy of the workflow runs the check with no edit. If the field were ever absent from the event, the check would run, which fails the publish and leaves the wiki as it was.

**Rejected.** A condition on the repository name: a rename of the template's name through a generated repository's files could carry the skip into it. Filling in the skeletons so that they pass: the placeholder text is what an add-on replaces. Removing the step from the template's copy: the add-ons would not inherit it.

**Companion.** `UAMS-Web/statamic-addon-template#134`.

## 2026-12-12: The schema-template work is its own add-on, `aether-schema` (UAMS-Web/aether-schema#1)

**Decision.** This repository is the home of the schema-template engine and its resolvers, which move here from the site. It started from `UAMS-Web/statamic-addon-template` at `27967b8`, with no `LICENSE` yet. What moves, and how the add-on reaches what stays in the host, is listed by `UAMS-Web/aether-schema#3`.

**Why.** More than one add-on needs the engine, so it needs a shared home that they can require.

**Rejected.** Moving it into `UAMS-Web/aether-clinical` or `UAMS-Web/aether-shared`.

**Companion.** `UAMS-Web/aether-clinical#156`.

## 2026-12-12: The add-on is MIT licensed, ahead of UAMS legal's decision (UAMS-Web/aether-schema#2)

**Decision.** `aether-schema` is MIT licensed: a `LICENSE` file with the MIT text and `"license": "MIT"` in `composer.json`, the same file as `UAMS-Web/aether-redirects`. The README's License section names it and links the file, and `tests/Unit/ReadmeTest.php` and `tests/Unit/SubmissionReadinessTest.php` pin both.

**Why.** A public package needs a declared license, and the sibling add-ons are MIT. The file can change if UAMS legal decides otherwise in `UAMS-Web/uams-statamic#261`, which no longer gates this.

**Rejected.** Waiting for UAMS legal before declaring a license.

**Companion.** `UAMS-Web/aether-publishing#10`.

## 2026-12-12: What `aether-schema` takes from the site, and what it asks of the host (UAMS-Web/aether-schema#3)

**Decision.** The add-on takes the schema-template engine, both relationship resolvers and the seven tags that call them, and then the schema Control Panel screens, cache commands, invalidation listener, static-cache guard and fieldtypes (#20, last). It owns one content definition, the `schema_object` blueprint of the `schema_objects` collection; that collection's definition and entries stay with the host, with an optional publishable definition stub for a new host. The `schema_objects`, `subject_matter`, `clinical_specializations`, `geographic_locations`, `audio_series` and `uams_multisite_settings` names become config keys that default to those names. The `credentials` taxonomy is named only by the host's credential scope, which stays. No other collection, taxonomy or global set moves. The host binds `AssetPathIndex` and `OccupationOverview`, clinical mergers register through a registry, the generic helpers move here, and the warm collector reads `config('people.collection')`.

**Why.** Moving all seven tags leaves no engine class public for the sake of a tag left behind. One owner for the settings and the code that reads them gives another host a usable add-on. `aether-clinical` will require this add-on, so the add-on cannot require it. Only `schema_objects` belongs to the engine; the other definitions hold shared site data or already belong to other add-ons. A global set or taxonomy blueprint cannot be served from an add-on namespace the way a collection blueprint can, and Statamic 6.43.2 reads one directory per content store (read in the source, not tested).

**Rejected.** Moving only the tags named by the ticket. Leaving the Control Panel in the site. Keeping the site's names written in the code. Shipping every definition and blueprint from the add-on. Requiring `aether-clinical` or `aether-people`.

**What is read, and where it goes.** Read from `UAMS-Web/uams-statamic` at `1411ac028ae54b219c890d34f4d338bdc1035f5f`, by reading only. `ST/` is `app/Services/SchemaTemplates/`; a number after a name is a line at that commit.

The engine is 69 files: 23 in `ST/`, 31 in `ST/Mergers/` (30 mergers and their interface), `app/Tags/Schema/SchemaPropertyValidator.php`, seven tags and seven other classes. It was found by following every `App\` reference from the output service, cascade, deduplication, fragment cache, emit context, runtime stack, profiler, tag-field helper, resolver and tags. Class names built from strings, or named only in templates, YAML or content, are not seen.

| Tag (`app/Tags/`) | Calls, at line | Ticket |
|---|---|---|
| `SchemaLdJson` (`schema_ld_json`) | output service 56 | #18 |
| `SchemaTemplateNode` (`schema_template_node`) | output service 130; emit context and stack 416 | #18 |
| `GetSchemaSlot` (`get_schema_slot`) | output service 131 | #18 |
| `SchemaCountry` (`schema_country`) | deduplication 135; emit context and stack 210; fragment at-id 364 | #18 |
| `SchemaThingFromRelationship` (`schema_thing_from_relationship`) | resolver 187 | #19 |
| `SchemaSubjectMatterKeywords` (`schema_subject_matter_keywords`) | resolver 92 | #19 |
| `SchemaThingRefs` (`schema_thing_refs`) | refs resolver 150 | #19 |

| What the host supplies | Read at | Destination |
|---|---|---|
| `schema_templates.json_ld_cache.*` | output service 351; fragment cache 66; output cache 43; warm collector 791; invalidation listener 72 | keys unchanged (#17, #20) |
| `schema_templates.json_ld_compose_profile.*` | profiler 36; resolver 108 | keys unchanged (#15, #19) |
| `schema_templates.training_accreditors` | not the engine | stays in host |
| `schema_object.entries_collection` | `ST/SchemaTemplatesFields.php` 221 | #20 |
| `app.url`; `services.onet_web_services.*` | fragment at-id 43; O*NET service 58 | Laravel; stays in host |
| Cache entries, locks and request attributes | output cache 46-377; fragment cache 125; field repository 15; output service 124-768; profiler 63 | names unchanged |
| Route parameter and `Data::findByRequestUrl()` | output service 6256; resolver 4088 | Statamic, unchanged |
| `schema_objects` collection | output service 855; refs resolver 513 | config key (#18) |
| `subject_matter`, `clinical_specializations` collections | resolver 63, 69 | config keys (#19) |
| `geographic_locations` | refs resolver 57 | config key (#19) |
| `audio_series` taxonomy, fields `series`, `subtype` | `app/Support/AudioSeries.php` 34 | config key (#15) |
| `credentials` taxonomy, fields `ctdl.ceterms_credential_type`, `ctdl.ceterms_type` | host scope 36 | stays in host |
| `uams_multisite_settings` global set, `schema_subject`, `schema_website` | cascade 219 | config key (#17) |
| Global sets named by tag parameters | resolver 1363; refs resolver 265 | unchanged |
| Entry fields `schema_templates`, `schema`, `inherit_from`, `schema_medicalorganization_subtype`, `same_as` | cascade 80, 417; output service 1038; resolver 4984 | unchanged |
| `inject.schema_templates.*` in collection and taxonomy YAML | section and blueprint defaults repositories 19 | unchanged (#17) |
| `resources/addons/schema-templates.yaml` | site defaults repository 18 | stays at that path in the host (#17) |
| `FieldRepository` extension | `app/Providers/SchemaTemplatesServiceProvider.php` 34 | moves (#17) |
| Static-cache middleware and listener registration | `SchemaStaticCacheServiceProvider`, `EventServiceProvider` 140 | #20 |

The per-field handle rows are not exhaustive: the large files were searched, not read line by line.

The six `SchemaThingFromRelationshipResolver*Test.php` files under `tests/Feature/Services/SchemaTemplates/` run on the site's `Tests\TestCase`. `AssetContextTest`, `EntryContextTest`, `GlobalsContextTest` and `ResolveTest` showed no need for site content; `HelpersTest` needs the asset-metadata table and `App\Models\Asset` (667); `Test` needs real terms and entries (153, 1616, 2114), which fixtures replace (#19). No test was run.

| `App\` name | Defined in | Read at | Destination |
|---|---|---|---|
| `Models\Asset` | `Models/Asset.php` | SchemaThingFromRelationshipResolver 4665 | stays in host, behind `AssetPathIndex` (#19) |
| `Scopes\CredentialTypeCertification` | `Scopes/CredentialTypeCertification.php` | SchemaThingFromRelationshipResolver 2511 | stays in host; the add-on declares its own three constants (#19) |
| `Services\Encoding\UrlSafeBase64StringCodec` | `Services/Encoding/UrlSafeBase64StringCodec.php` | SchemaJsonLdFragmentAtId 50 | moves (#15) |
| `Services\OnetWebServices\OnetOccupationOverviewService` | `Services/OnetWebServices/OnetOccupationOverviewService.php` | OnetSocOccupationCodeMerger 22 | stays in host, behind `OccupationOverview` (#16) |
| `Services\SchemaTemplates\JsonLdCompositionProfiler` | `ST/JsonLdCompositionProfiler.php` | SchemaOutputService 224, SchemaThingFromRelationshipResolver 58 | moves (#15) |
| `Services\SchemaTemplates\MedicalOrganizationSubtypeAtTypeResolver` | `ST/MedicalOrganizationSubtypeAtTypeResolver.php` | SchemaOutputService 225 | moves (#18) |
| `Services\SchemaTemplates\Mergers\AhaidMerger` | `ST/Mergers/AhaidMerger.php` | SchemaClassificationsIdentifiersMerger 54 | moves (#16) |
| `Services\SchemaTemplates\Mergers\CageMerger` | `ST/Mergers/CageMerger.php` | SchemaClassificationsIdentifiersMerger 55 | moves (#16) |
| `Services\SchemaTemplates\Mergers\CmsCertificationNumberMerger` | `ST/Mergers/CmsCertificationNumberMerger.php` | SchemaClassificationsIdentifiersMerger 56 | moves (#16) |
| `Services\SchemaTemplates\Mergers\CmsSpecialtyCodeMerger` | `ST/Mergers/CmsSpecialtyCodeMerger.php` | SchemaClassificationsIdentifiersMerger 57 | already in `aether-clinical`; registers through the registry (#16) |
| `Services\SchemaTemplates\Mergers\DunsMerger` | `ST/Mergers/DunsMerger.php` | SchemaClassificationsIdentifiersMerger 58 | moves (#16) |
| `Services\SchemaTemplates\Mergers\EinMerger` | `ST/Mergers/EinMerger.php` | SchemaClassificationsIdentifiersMerger 59 | moves (#16) |
| `Services\SchemaTemplates\Mergers\GlnMerger` | `ST/Mergers/GlnMerger.php` | SchemaClassificationsIdentifiersMerger 60 | moves (#16) |
| `Services\SchemaTemplates\Mergers\GoogleCidMerger` | `ST/Mergers/GoogleCidMerger.php` | SchemaClassificationsIdentifiersMerger 61 | moves (#16) |
| `Services\SchemaTemplates\Mergers\GoogleScholarAuthorIdMerger` | `ST/Mergers/GoogleScholarAuthorIdMerger.php` | SchemaClassificationsIdentifiersMerger 62 | moves (#16) |
| `Services\SchemaTemplates\Mergers\GoogleTagManagerContainerIdMerger` | `ST/Mergers/GoogleTagManagerContainerIdMerger.php` | SchemaClassificationsIdentifiersMerger 63 | moves (#16) |
| `Services\SchemaTemplates\Mergers\HealthCareProviderTaxonomyCodeMerger` | `ST/Mergers/HealthCareProviderTaxonomyCodeMerger.php` | SchemaClassificationsIdentifiersMerger 64 | already in `aether-clinical`; registers through the registry (#16) |
| `Services\SchemaTemplates\Mergers\IpedsMerger` | `ST/Mergers/IpedsMerger.php` | SchemaClassificationsIdentifiersMerger 65 | moves (#16) |
| `Services\SchemaTemplates\Mergers\Isco08CodeMerger` | `ST/Mergers/Isco08CodeMerger.php` | SchemaClassificationsIdentifiersMerger 66 | moves (#16) |
| `Services\SchemaTemplates\Mergers\IsicRev4CodeMerger` | `ST/Mergers/IsicRev4CodeMerger.php` | SchemaClassificationsIdentifiersMerger 67 | moves (#16) |
| `Services\SchemaTemplates\Mergers\Iso6523CodeMerger` | `ST/Mergers/Iso6523CodeMerger.php` | SchemaClassificationsIdentifiersMerger 68 | moves (#16) |
| `Services\SchemaTemplates\Mergers\LegalEntityIdentifierMerger` | `ST/Mergers/LegalEntityIdentifierMerger.php` | SchemaClassificationsIdentifiersMerger 69 | moves (#16) |
| `Services\SchemaTemplates\Mergers\NaicsMerger` | `ST/Mergers/NaicsMerger.php` | SchemaClassificationsIdentifiersMerger 70 | moves (#16) |
| `Services\SchemaTemplates\Mergers\NpiMerger` | `ST/Mergers/NpiMerger.php` | SchemaClassificationsIdentifiersMerger 71 | moves (#16) |
| `Services\SchemaTemplates\Mergers\OnetSocOccupationCodeMerger` | `ST/Mergers/OnetSocOccupationCodeMerger.php` | SchemaClassificationsIdentifiersMerger 72 | moves (#16) |
| `Services\SchemaTemplates\Mergers\OpeIdMerger` | `ST/Mergers/OpeIdMerger.php` | SchemaClassificationsIdentifiersMerger 73 | moves (#16) |
| `Services\SchemaTemplates\Mergers\OrcidMerger` | `ST/Mergers/OrcidMerger.php` | SchemaClassificationsIdentifiersMerger 74 | moves (#16) |
| `Services\SchemaTemplates\Mergers\PmidMerger` | `ST/Mergers/PmidMerger.php` | SchemaClassificationsIdentifiersMerger 75 | moves (#16) |
| `Services\SchemaTemplates\Mergers\PubmedAuthorIdMerger` | `ST/Mergers/PubmedAuthorIdMerger.php` | SchemaClassificationsIdentifiersMerger 76 | moves (#16) |
| `Services\SchemaTemplates\Mergers\ResearcherIdMerger` | `ST/Mergers/ResearcherIdMerger.php` | SchemaClassificationsIdentifiersMerger 77 | moves (#16) |
| `Services\SchemaTemplates\Mergers\RxcuiMerger` | `ST/Mergers/RxcuiMerger.php` | SchemaClassificationsIdentifiersMerger 78 | moves (#16) |
| `Services\SchemaTemplates\Mergers\SchemaIdentifierMergerInterface` | `ST/Mergers/SchemaIdentifierMergerInterface.php` | AhaidMerger 12, CageMerger 12, CmsCertificationNumberMerger 15 | replaced by the `aether-shared` interface (#16) |
| `Services\SchemaTemplates\Mergers\ScopusAuthorIdMerger` | `ST/Mergers/ScopusAuthorIdMerger.php` | SchemaClassificationsIdentifiersMerger 79 | moves (#16) |
| `Services\SchemaTemplates\Mergers\TickerSymbolMerger` | `ST/Mergers/TickerSymbolMerger.php` | SchemaClassificationsIdentifiersMerger 80 | moves (#16) |
| `Services\SchemaTemplates\Mergers\UeiMerger` | `ST/Mergers/UeiMerger.php` | SchemaClassificationsIdentifiersMerger 81 | moves (#16) |
| `Services\SchemaTemplates\Mergers\VaStationIdMerger` | `ST/Mergers/VaStationIdMerger.php` | SchemaClassificationsIdentifiersMerger 82 | moves (#16) |
| `Services\SchemaTemplates\Mergers\VaSubstationIdMerger` | `ST/Mergers/VaSubstationIdMerger.php` | SchemaClassificationsIdentifiersMerger 83 | moves (#16) |
| `Services\SchemaTemplates\PodcastEpisodeAtTypeResolver` | `ST/PodcastEpisodeAtTypeResolver.php` | SchemaOutputService 226 | moves (#18) |
| `Services\SchemaTemplates\SchemaBlueprintDefaultsRepository` | `ST/SchemaBlueprintDefaultsRepository.php` | SchemaTemplatesCascadeService 39 | moves (#17) |
| `Services\SchemaTemplates\SchemaClassificationsIdentifiersMerger` | `ST/SchemaClassificationsIdentifiersMerger.php` | SchemaOutputService 221 | moves (#18) |
| `Services\SchemaTemplates\SchemaFieldRepository` | `ST/SchemaFieldRepository.php` | SchemaOutputService 527 | moves (#17) |
| `Services\SchemaTemplates\SchemaJsonLdAtIdDeduplication` | `ST/SchemaJsonLdAtIdDeduplication.php` | SchemaOutputService 222, SchemaThingFromRelationshipResolver 80, SchemaCountry 135 | moves (#15) |
| `Services\SchemaTemplates\SchemaJsonLdFragmentAtId` | `ST/SchemaJsonLdFragmentAtId.php` | SchemaThingFromRelationshipResolver 3588, SchemaCountry 364 | moves (#17) |
| `Services\SchemaTemplates\SchemaJsonLdFragmentCache` | `ST/SchemaJsonLdFragmentCache.php` | SchemaThingFromRelationshipResolver 81 | moves (#17) |
| `Services\SchemaTemplates\SchemaJsonLdOutputCache` | `ST/SchemaJsonLdOutputCache.php` | SchemaOutputService 402, SchemaJsonLdFragmentCache 40 | moves (#17) |
| `Services\SchemaTemplates\SchemaJsonLdSchemaObjectEmissionCoordinator` | `ST/SchemaJsonLdSchemaObjectEmissionCoordinator.php` | SchemaOutputService 223, SchemaThingRefsResolver 37 | moves (#18) |
| `Services\SchemaTemplates\SchemaOutputService` | `ST/SchemaOutputService.php` | SchemaThingFromRelationshipResolver 78, SchemaLdJson 56, SchemaTemplateNode 130 | moves (#18) |
| `Services\SchemaTemplates\SchemaSectionDefaultsRepository` | `ST/SchemaSectionDefaultsRepository.php` | SchemaTemplatesCascadeService 38 | moves (#17) |
| `Services\SchemaTemplates\SchemaSiteDefaultsRepository` | `ST/SchemaSiteDefaultsRepository.php` | SchemaTemplatesCascadeService 37 | moves (#17) |
| `Services\SchemaTemplates\SchemaTagFieldHandles` | `ST/SchemaTagFieldHandles.php` | SchemaThingFromRelationshipResolver 2042, SchemaThingRefs 116, SchemaThingRefsResolver 54 | moves (#15) |
| `Services\SchemaTemplates\SchemaTemplateEmitContext` | `ST/SchemaTemplateEmitContext.php` | SchemaOutputService 2248, SchemaTemplateEmitContextRuntimeStack 16, SchemaThingFromRelationshipResolver 139 | moves (#15) |
| `Services\SchemaTemplates\SchemaTemplateEmitContextRuntimeStack` | `ST/SchemaTemplateEmitContextRuntimeStack.php` | SchemaOutputService 3389, SchemaThingFromRelationshipResolver 145, SchemaTemplateNode 418 | moves (#15) |
| `Services\SchemaTemplates\SchemaTemplateInstanceWatermarkBag` | `ST/SchemaTemplateInstanceWatermarkBag.php` | SchemaOutputService 560, SchemaTemplateEmitContext 60, SchemaJsonLdSchemaObjectEmissionCoordinator 54 | moves (#15) |
| `Services\SchemaTemplates\SchemaTemplateNodeBuildStack` | `ST/SchemaTemplateNodeBuildStack.php` | SchemaOutputService 2002 | moves (#15) |
| `Services\SchemaTemplates\SchemaTemplatesCascadeService` | `ST/SchemaTemplatesCascadeService.php` | SchemaOutputService 220, SchemaThingFromRelationshipResolver 79 | moves (#17) |
| `Services\SchemaTemplates\SchemaThingFromRelationshipResolver` | `ST/SchemaThingFromRelationshipResolver.php` | SchemaThingFromRelationship 187, SchemaSubjectMatterKeywords 92 | moves (#19) |
| `Services\SchemaTemplates\SchemaThingRefsResolver` | `ST/SchemaThingRefsResolver.php` | SchemaThingRefs 150 | moves (#19) |
| `Services\SchemaTemplates\SupersededSchemaJsonLdRebuild` | `ST/SupersededSchemaJsonLdRebuild.php` | SchemaJsonLdOutputCache 358 | moves (#17) |
| `Support\AudioSeries` | `Support/AudioSeries.php` | SchemaOutputService 1493 | moves (#15) |
| `Support\RequestAttributeMemo` | `Support/RequestAttributeMemo.php` | SchemaOutputService 3717, SchemaTemplatesCascadeService 214, SchemaSiteDefaultsRepository 68 | moves (#15) |
| `Support\Statamic\Tags\TagParam` | `Support/Statamic/Tags/TagParam.php` | SchemaThingFromRelationship 137 | replaced by `aether-shared` `Tags\TagParam` (#19) |
| `Tags\Schema\SchemaPropertyValidator` | `Tags/Schema/SchemaPropertyValidator.php` | SchemaOutputService 1249 | moves (#15) |

The Control Panel files that #20 moves were identified by their references and not read; #20 lists what they read before code moves. The site switches over in one change, `UAMS-Web/uams-statamic#2018`.

**Companion.** `UAMS-Web/aether-schema#3`; tickets #15 to #20 and `UAMS-Web/uams-statamic#2018`.

## 2026-12-12: The entry picker's scope and rule move into `aether-enums` (UAMS-Web/aether-schema#35)

**Decision.** The `entries_by_schema_type_<type>` query scope, the `entry_schema_type_in` validation rule, and the cache and command behind the scope move into `aether-enums`.

**Why.** Blueprints in the site, `aether-campus`, `aether-geography`, `aether-people` and `aether-clinical` name them, and `aether-enums` is the one package all of them can require without a dependency loop. It already holds the `SchemaType` list both are built on.

**Rejected.** `aether-schema`: `aether-shared` requires `aether-geography` and `aether-schema` requires `aether-shared`, so `aether-geography` could not require it. Staying a host contract: every other host would have to write both.

**Build.** UAMS-Web/aether-enums#164, UAMS-Web/uams-statamic#2041 and UAMS-Web/aether-schema#42.

## 2026-12-14: The `statamic/cms` floor is `^6.43.2` (UAMS-Web/aether-schema#60)

**Decision.** `composer.json` requires `statamic/cms` `^6.43.2`, as every repository's does.

**Why.** The repository owner decided one floor for every repository. It is also the version this repository locks and tests, so the declared floor is one the chain runs.

**Rejected.** Keeping `^6.35` and lowering to it in CI by removing `uams-web/patches-statamic-cms`: the job would test a version no site is asked to run.

## 2026-12-24: Ten site tags and one modifier move into the add-on (UAMS-Web/aether-schema#87)

**Decision.** The tags `schema_amenity_features`, `schema_geo_coordinates`, `schema_language`, `schema_languages`, `schema_location_contact_points`, `schema_location_identifiers`, `schema_medical_codes`, `schema_pronounceable_text` and `schema_pronouns`, and the modifier `digital_source_type_value_schema`, move from the site into `src/Tags` and `src/Modifiers`, with their tests. The tag `get_schema_logo_urls` was part of this move and later left the add-on for `aether-multisite-identities` (UAMS-Web/aether-schema#116). Handles are unchanged, so a template that calls one needs no edit. Only the namespace changes.

**Why.** Each tag builds a piece of JSON-LD that the add-on's templates call, and the modifier reads a payload the same templates pipe. A host that installs the add-on then gets every handle its templates use. Their only dependencies are classes the add-on or `aether-shared` and `aether-enums` already provide.

**Stays with the site.** The site's own copies are deleted by a separate change on the site, once it requires a release carrying these. `SchemaLocationHours`, `SchemaTrainingAccreditorJson`, `FormatSchemaDate` and `SchemaServiceProvider` stay: none of the four is part of this slice.

**Rejected.** Adding the ten tags to the add-on's content allow list now: the move changes where the classes live and no output, and the host keeps listing what it lists. Reproducing the site's `SchemaObjectFragmentBuilder` in the add-on for two tests: the two tests that compared a constant with its output now pin the constant's value.

**Build.** UAMS-Web/aether-schema#87.

## 2026-12-24: `SchemaObjectFragmentBuilder` and the five tags that call it move into the add-on (UAMS-Web/aether-schema#88)

**Decision.** `SchemaObjectFragmentBuilder` moves from the site into `src/Templates`, and the tags `schema_object`, `schema_org_term_uris`, `schema_payment_methods`, `schema_place` and `schema_administrative_areas` move into `src/Tags`, with their tests. Handles are unchanged, so a template that calls one needs no edit. The builder keeps its public methods and signatures, and only the namespace changes.

**Why.** The builder was the one engine class the add-on left in the site, and it is why those five tags could not move on their own. Its only import is `Statamic\Fields\Value`, so nothing ties it to the site. With it here, a host that installs the add-on gets every handle the add-on's templates use.

**Stays with the site.** The site's own copies are deleted by a separate change on the site, once it requires a release carrying these. `SchemaLocationHours`, `SubsiteHubResolver` and `SchemaAssetPathIndex` stay: they depend on `aether-clinical` or the site's own models.

**Rejected.** Adding the five tags to the add-on's content allow list now: the move changes where the classes live and no output, and the host keeps listing what it lists.

**Build.** UAMS-Web/aether-schema#88.

## 2026-12-25: `get_schema_logo_urls` leaves the add-on for `aether-multisite-identities` (UAMS-Web/aether-schema#116)

**Decision.** `src/Tags/GetSchemaLogoUrls.php`, its test and its row in the wiki reference are removed. The tag is registered by `aether-multisite-identities`, and this add-on no longer ships a copy. The 2026-12-24 entry for UAMS-Web/aether-schema#87 no longer lists it among the tags this add-on keeps.

**Why.** A Statamic tag is registered by its handle, so a host that installs both add-ons gets one `get_schema_logo_urls`, and which copy depends on provider order. The copies differ: this add-on's read the hard-coded global set `uams_multisite_settings` and asset container `logos`, while the one in `aether-multisite-identities` reads the set, the container and the header and footer logo fields from its own configuration. The tag reads only the identity global set, which `aether-multisite-identities` owns (UAMS-Web/aether-multisite-identities#11, shipped by UAMS-Web/aether-multisite-identities#40).

**Host requirement.** A template that calls the tag needs `uams-web/aether-multisite-identities` installed. It is a documented host requirement in the wiki reference, and `composer.json` is unchanged: no code in this add-on calls the tag, and a `require` would make every host of the add-on install an identity add-on that most of them do not use.

**Rejected.** A `require` on `uams-web/aether-multisite-identities`, for the reason above. A `suggest` entry: the wiki reference already names the package where a template author reads about the tag.

**Build.** UAMS-Web/aether-schema#116.

## 2026-12-31: The moved tags and the modifier are allowed in content (UAMS-Web/aether-schema#152)

**Decision.** `ServiceProvider` adds the fourteen tags that UAMS-Web/aether-schema#87 and UAMS-Web/aether-schema#88 moved here, and the alias `schema_object_tag`, to Statamic's content tag allow list, and `digital_source_type_value_schema` to its content modifier allow list. `schema_ld_json` stays off the list: a layout prints it, and it is the tag that parses the templates. This replaces the choice in both 2026-12-24 entries to leave the lists alone.

**Why.** Those entries said that the move changes no output. It does. Statamic's `@default` entry covers a tag only while its class is in the host's `App\Tags` namespace, so each tag stopped printing in schema templates once this add-on registered it, with only a log warning. The host's list never named the tags, because it did not have to.

**What this opens.** Nothing content could not already do: each name was callable from content while its class was in the site. The tags build data from their parameters. None takes a file path, a view, a class name or code from content. `schema_location_contact_points` also reads one fixed global set.

**Rejected.** Asking each host to list the names in its own configuration: the add-on knows its tags, and a host that misses one gets no error.

**Guard.** `tests/Integration/ContentAllowListTest.php` reads the classes in `src/Tags` and `src/Modifiers` and fails when one is neither allowed nor named there as kept out.

**Build.** UAMS-Web/aether-schema#152.

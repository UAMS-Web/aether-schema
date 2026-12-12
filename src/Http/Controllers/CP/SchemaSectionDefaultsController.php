<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Http\Controllers\CP;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Statamic\CP\PublishForm;
use Statamic\Entries\Collection as CollectionInstance;
use Statamic\Facades\Collection;
use Statamic\Facades\Taxonomy;
use Statamic\Fields\Blueprint as FieldsBlueprint;
use Statamic\Http\Controllers\CP\CpController;
use Statamic\Taxonomies\Taxonomy as TaxonomyInstance;
use UAMSWeb\Aether\Schema\Templates\SchemaSectionDefaultsRepository;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesFields;

/**
 * CP controller for viewing and editing section-level schema-template defaults in the
 * schema-templates cascade.
 */
class SchemaSectionDefaultsController extends CpController
{
    public function index(): InertiaResponse
    {
        $this->authorize('edit schema section defaults');

        /** @var \Illuminate\Support\Collection<int|string, CollectionInstance> $allCollections */
        $allCollections = Collection::all();

        $collections = $allCollections
            ->map(fn (CollectionInstance $c): array => [
                'title' => $c->title(),
                'handle' => $c->handle(),
                'icon' => $c->icon(),
                'type' => 'collection',
            ])
            ->values()
            ->all();

        /** @var \Illuminate\Support\Collection<int|string, TaxonomyInstance> $allTaxonomies */
        $allTaxonomies = Taxonomy::all();

        $taxonomies = $allTaxonomies
            ->map(fn (TaxonomyInstance $t): array => [
                'title' => $t->title(),
                'handle' => $t->handle(),
                'icon' => 'taxonomies',
                'type' => 'taxonomy',
            ])
            ->values()
            ->all();

        return Inertia::render('aether-schema::SchemaTemplatesSectionDefaultsIndex', [
            'collections' => $collections,
            'taxonomies' => $taxonomies,
        ]);
    }

    public function edit(string $sectionType, string $sectionHandle): mixed
    {
        $this->authorize('edit schema section defaults');

        $repository = app(SchemaSectionDefaultsRepository::class);
        $sectionDefaults = $repository->get($sectionHandle, $sectionType);

        $section = $sectionType === 'collection'
            ? Collection::find($sectionHandle)
            : Taxonomy::find($sectionHandle);
        $rawSectionTitle = $section && method_exists($section, 'title') ? $section->title() : $sectionHandle;
        // The title is only concatenated below, which turns any scalar into the same text the cast does.
        // @pest-mutate-ignore: RemoveStringCast
        $sectionTitle = is_scalar($rawSectionTitle) ? (string) $rawSectionTitle : $sectionHandle;

        // The `enabled` field's own default is also `inherit`, so the form shows it whether or not this sets it.
        // @pest-mutate-ignore: RemoveArrayItem
        $values = array_merge(['enabled' => 'inherit'], $sectionDefaults);

        $updateRoute = cp_route('schema-templates.section-defaults.update', [$sectionType, $sectionHandle]);

        return PublishForm::make($this->sectionBlueprint())
            ->icon('folder')
            ->title($sectionTitle.': '.__('Schema Section Defaults'))
            ->values($values)
            ->submittingTo(\is_string($updateRoute) ? $updateRoute : '');
    }

    /**
     * @return array{saved: bool}
     */
    public function update(string $sectionType, string $sectionHandle, Request $request): array
    {
        $this->authorize('edit schema section defaults');

        /** @var array<string, mixed> $values */
        $values = PublishForm::make($this->sectionBlueprint())->submit($request->all());
        $filtered = array_filter($values, fn ($v): bool => $v !== null && $v !== '');

        app(SchemaSectionDefaultsRepository::class)->put($sectionHandle, $sectionType, $filtered);

        return ['saved' => true];
    }

    protected function sectionBlueprint(): FieldsBlueprint
    {
        return SchemaTemplatesFields::toBlueprint(
            SchemaTemplatesFields::sectionDefaults()
        );
    }
}

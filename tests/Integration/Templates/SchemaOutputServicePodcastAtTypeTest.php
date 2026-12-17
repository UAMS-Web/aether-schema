<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Entries\Collection as EntryCollection;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Entry;
use Statamic\Taxonomies\Taxonomy as SeriesTaxonomy;
use Statamic\Taxonomies\Term as SeriesTerm;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\MedicalOrganizationSubtypeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\PodcastEpisodeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaClassificationsIdentifiersMerger;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdSchemaObjectEmissionCoordinator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\AntlersContextBuilder;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\AntlersTemplateReferences;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\CanonicalAtIdResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\EffectiveSchemaResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\EntriesFieldHydrator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\JsonLdBuildProgress;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\JsonLdGraphInflater;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\ObjectIdentityKeys;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\PrimaryRelatedTaxonomyTerm;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\PropertyValueResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\SchemaOutputCollaborators;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\TemplateInstanceWatermarks;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\TermsLikeAugmentHydrator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\TermsLikeBlueprintFields;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\TermSlugHydrator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;

uses(MockeryPHPUnitIntegration::class);

covers(
    SchemaOutputService::class,
    AntlersContextBuilder::class,
    AntlersTemplateReferences::class,
    CanonicalAtIdResolver::class,
    EffectiveSchemaResolver::class,
    EntriesFieldHydrator::class,
    JsonLdBuildProgress::class,
    JsonLdGraphInflater::class,
    ObjectIdentityKeys::class,
    PrimaryRelatedTaxonomyTerm::class,
    PropertyValueResolver::class,
    SchemaOutputCollaborators::class,
    TemplateInstanceWatermarks::class,
    TermSlugHydrator::class,
    TermsLikeAugmentHydrator::class,
    TermsLikeBlueprintFields::class,
);

beforeEach(function (): void {
    $this->stache = isolateStache();

    Blueprint::setDirectory($this->stache.'/blueprints');
    $blueprint = Blueprint::makeFromFields(['series' => ['type' => 'terms', 'taxonomies' => ['audio_series'], 'max_items' => 1]]);
    $blueprint->setHandle('audio');
    $blueprint->setNamespace('collections.posts');
    $blueprint->save();

    $posts = new EntryCollection;
    $posts->handle('posts');
    $posts->save();

    $series = new SeriesTaxonomy;
    $series->handle('audio_series');
    $series->title('Audio Series');
    $series->save();

    foreach (['podcast-series' => ['title' => 'Podcast', 'subtype' => ['podcast']], 'radio-series' => ['title' => 'Radio']] as $slug => $data) {
        $term = new SeriesTerm;
        $term->taxonomy('audio_series');
        $term->slug($slug);
        $term->dataForLocale('default', $data);
        $term->save();
    }
});

afterEach(function (): void {
    File::deleteDirectory($this->stache);
});

/**
 * Pins the early nulls of {@see SchemaOutputService::resolvePodcastEpisodeAtType()}:
 * no entry or no declared types, and a podcast entry for which the co-typing
 * resolver adds nothing. The resolver is a mock handed to the constructor.
 */

/**
 * The service built with the given podcast co-typing resolver.
 */
function sosPodcastService(PodcastEpisodeAtTypeResolver $resolver): SchemaOutputService
{
    return new SchemaOutputService(
        app(SchemaTemplatesCascadeService::class),
        app(SchemaClassificationsIdentifiersMerger::class),
        app(SchemaJsonLdAtIdDeduplication::class),
        app(SchemaJsonLdSchemaObjectEmissionCoordinator::class),
        app(JsonLdCompositionProfiler::class),
        app(MedicalOrganizationSubtypeAtTypeResolver::class),
        $resolver
    );
}

/**
 * An in-memory posts entry whose `series` is the given audio series slug.
 */
function sosPodcastEntry(string $series): StatamicEntry
{
    $entry = Entry::make();

    if (! $entry instanceof StatamicEntry) {
        throw new RuntimeException('Entry::make() did not return a concrete entry');
    }

    $entry->collection('posts');
    $entry->blueprint('audio');
    $entry->locale('default');
    $entry->id('e-podcast');
    $entry->slug('e-podcast');
    $entry->data(['series' => $series]);

    return $entry;
}

/**
 * A co-typing resolver mock that answers the given @type list.
 *
 * @param  array<int, string>  $answer  What `resolve()` returns.
 */
function sosPodcastResolver(array $answer): PodcastEpisodeAtTypeResolver&MockInterface
{
    /** @var PodcastEpisodeAtTypeResolver&MockInterface $resolver */
    $resolver = double(PodcastEpisodeAtTypeResolver::class);
    $resolver->shouldReceive('resolve')->andReturn($answer);

    return $resolver;
}

it('gives no podcast @type without an entry or declared types', function (): void {
    $resolver = double(PodcastEpisodeAtTypeResolver::class);
    $resolver->shouldNotReceive('resolve');

    $service = sosPodcastService($resolver);

    expect($service->resolvePodcastEpisodeAtType(null, ['Article']))->toBeNull();
    expect($service->resolvePodcastEpisodeAtType(sosPodcastEntry('podcast-series'), []))->toBeNull();
});

it('gives no podcast @type when the resolver adds nothing for a podcast entry', function (): void {
    expect(sosPodcastService(sosPodcastResolver([]))->resolvePodcastEpisodeAtType(sosPodcastEntry('podcast-series'), ['Article']))
        ->toBeNull();
});

it("gives the resolver's @type for a podcast entry", function (): void {
    expect(sosPodcastService(sosPodcastResolver(['Article', 'PodcastEpisode']))->resolvePodcastEpisodeAtType(sosPodcastEntry('podcast-series'), ['Article']))
        ->toBe(['Article', 'PodcastEpisode']);
});

it('gives no podcast @type for an entry whose series is not a podcast', function (): void {
    $resolver = double(PodcastEpisodeAtTypeResolver::class);
    $resolver->shouldNotReceive('resolve');

    expect(sosPodcastService($resolver)->resolvePodcastEpisodeAtType(sosPodcastEntry('radio-series'), ['Article']))
        ->toBeNull();
});

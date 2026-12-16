<?php

declare(strict_types=1);

use UAMSWeb\Aether\Schema\Templates\PodcastEpisodeAtTypeResolver;

covers(PodcastEpisodeAtTypeResolver::class);

/**
 * Narrow mutate coverage for PodcastEpisodeAtTypeResolver.
 */
it('appends PodcastEpisode to CreativeWork nodes and subtypes', function (): void {
    $resolver = new PodcastEpisodeAtTypeResolver;

    expect($resolver->resolve(['Article']))->toBe(['Article', 'PodcastEpisode'])
        ->and($resolver->resolve(['CreativeWork']))->toBe(['CreativeWork', 'PodcastEpisode'])
        ->and($resolver->resolve(['NewsArticle']))->toBe(['NewsArticle', 'PodcastEpisode'])
        ->and($resolver->resolve(['Article', 'CreativeWork']))
        ->toBe(['Article', 'CreativeWork', 'PodcastEpisode']);
});

it('returns an empty list when PodcastEpisode is already declared', function (): void {
    $resolver = new PodcastEpisodeAtTypeResolver;

    expect($resolver->resolve(['PodcastEpisode']))->toBe([])
        ->and($resolver->resolve(['Article', 'PodcastEpisode']))->toBe([]);
});

it('returns an empty list for non-CreativeWork, empty, or unknown types', function (): void {
    $resolver = new PodcastEpisodeAtTypeResolver;

    expect($resolver->resolve(['MedicalClinic']))->toBe([])
        ->and($resolver->resolve(['Person']))->toBe([])
        ->and($resolver->resolve(['Organization']))->toBe([])
        ->and($resolver->resolve([]))->toBe([])
        ->and($resolver->resolve(['NotARealSchemaType']))->toBe([]);
});

it('compares the declared types strictly, so a value that merely equals the name does not count as declared', function (): void {
    $resolver = new PodcastEpisodeAtTypeResolver;

    // `true` equals every non-empty string under a loose comparison
    expect(new ReflectionMethod($resolver, 'resolve')->invoke($resolver, ['Article', true]))->toBe(['Article', true, 'PodcastEpisode']);
});

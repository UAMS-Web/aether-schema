<?php

declare(strict_types=1);

use UAMSWeb\Aether\Schema\Templates\PodcastEpisodeAtTypeResolver;

/**
 * The pure @type rule: co-type a CreativeWork node as a PodcastEpisode.
 */
beforeEach(function (): void {
    $this->resolver = new PodcastEpisodeAtTypeResolver;
});

it('appends PodcastEpisode to a declared Article', function (): void {
    /** @var PodcastEpisodeAtTypeResolver $resolver */
    $resolver = $this->resolver;
    expect($resolver->resolve(['Article']))->toBe(['Article', 'PodcastEpisode']);
});

it('appends PodcastEpisode to the base CreativeWork type', function (): void {
    /** @var PodcastEpisodeAtTypeResolver $resolver */
    $resolver = $this->resolver;
    expect($resolver->resolve(['CreativeWork']))->toBe(['CreativeWork', 'PodcastEpisode']);
});

it('appends PodcastEpisode to a deeper Article subtype', function (): void {
    /** @var PodcastEpisodeAtTypeResolver $resolver */
    $resolver = $this->resolver;
    expect($resolver->resolve(['NewsArticle']))->toBe(['NewsArticle', 'PodcastEpisode']);
});

it('preserves multiple declared types and appends PodcastEpisode once', function (): void {
    /** @var PodcastEpisodeAtTypeResolver $resolver */
    $resolver = $this->resolver;
    expect($resolver->resolve(['Article', 'CreativeWork']))
        ->toBe(['Article', 'CreativeWork', 'PodcastEpisode']);
});

it('returns [] when PodcastEpisode is already declared', function (): void {
    /** @var PodcastEpisodeAtTypeResolver $resolver */
    $resolver = $this->resolver;
    expect($resolver->resolve(['PodcastEpisode']))->toBe([])
        ->and($resolver->resolve(['Article', 'PodcastEpisode']))->toBe([]);
});

it('returns [] for a non-CreativeWork type so it is not co-typed', function (): void {
    /** @var PodcastEpisodeAtTypeResolver $resolver */
    $resolver = $this->resolver;
    expect($resolver->resolve(['MedicalClinic']))->toBe([])
        ->and($resolver->resolve(['Person']))->toBe([])
        ->and($resolver->resolve(['Organization']))->toBe([]);
});

it('returns [] for an empty or unknown type list', function (): void {
    /** @var PodcastEpisodeAtTypeResolver $resolver */
    $resolver = $this->resolver;
    expect($resolver->resolve([]))->toBe([])
        ->and($resolver->resolve(['NotARealSchemaType']))->toBe([]);
});

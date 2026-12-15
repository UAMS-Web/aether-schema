<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Entries\Entry;
use Statamic\Facades\Term;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Value;
use Statamic\Taxonomies\LocalizedTerm;
use UAMSWeb\Aether\Schema\Support\AudioSeries;

uses(MockeryPHPUnitIntegration::class);

/**
 * The guards in {@see AudioSeries} that ordinary stored content does not
 * reach: an entry with no blueprint or no `series` field, a `series`
 * field whose taxonomies or a term whose subtypes would match only loosely, a
 * stored subtype that is not a list, and the raw `series` values the term-id
 * reader skips.
 *
 * Anonymous-class doubles and a faked `Term` facade, so no stored content.
 *
 * @command  vendor/bin/pest tests/Integration/Support/AudioSeriesTest.php
 */

/**
 * An entry double whose blueprint is the given one, storing `$series` in its
 * `series` field.
 */
function audioSeriesEntry(?Blueprint $blueprint, mixed $series = null): Entry
{
    return new class($blueprint, $series) extends Entry
    {
        public function __construct(private ?Blueprint $fakeBlueprint, private mixed $series) {}

        public function blueprint(mixed $blueprint = null): ?Blueprint
        {
            return $this->fakeBlueprint;
        }

        public function get(mixed $key, mixed $fallback = null): mixed
        {
            return $key === 'series' ? $this->series : $fallback;
        }
    };
}

/**
 * A blueprint double whose `series` field targets the given taxonomies, or that
 * has no `series` field when `$taxonomies` is null.
 */
function audioSeriesBlueprint(mixed $taxonomies): Blueprint
{
    $field = $taxonomies === null ? null : new Field('series', ['taxonomies' => $taxonomies]);

    return new class($field) extends Blueprint
    {
        public function __construct(private ?Field $fakeField) {}

        public function field(mixed $field): ?Field
        {
            return $field === 'series' ? $this->fakeField : null;
        }
    };
}

/**
 * Resolves `Term::find($id)` to a term double storing `$subtype` in its `subtype`
 * field, and every other id to nothing.
 *
 * @param  array<string, mixed>  $subtypesById
 */
function audioSeriesTerms(array $subtypesById): void
{
    Term::shouldReceive('find')->andReturnUsing(static function (string $id) use ($subtypesById): ?LocalizedTerm {
        if (! array_key_exists($id, $subtypesById)) {
            return null;
        }

        return new class($subtypesById[$id]) extends LocalizedTerm
        {
            public function __construct(private mixed $subtype) {}

            public function get(mixed $key, mixed $fallback = null): mixed
            {
                return $key === 'subtype' ? $this->subtype : $fallback;
            }
        };
    });
}

it('finds no subtype on an entry with no blueprint or no series field', function (?Blueprint $blueprint): void {
    Term::shouldReceive('find')->never();

    expect(AudioSeries::entrySeriesHasSubtype(audioSeriesEntry($blueprint, 'show'), 'podcast'))->toBeFalse();
})->with([
    'no blueprint' => fn (): ?Blueprint => null,
    'no series field' => fn (): Blueprint => audioSeriesBlueprint(null),
]);

it('treats the series field as audio only when it names the audio_series taxonomy exactly', function (mixed $taxonomies, bool $expected): void {
    audioSeriesTerms(['audio_series::show' => ['podcast']]);

    expect(AudioSeries::entrySeriesHasSubtype(audioSeriesEntry(audioSeriesBlueprint($taxonomies), 'show'), 'podcast'))->toBe($expected);
})->with([
    'audio_series' => [['audio_series'], true],
    'another taxonomy' => [['video_series'], false],
    'a value equal to it only loosely' => [[true], false],
    'not a list' => ['audio_series', false],
]);

it('matches a subtype only when the term declares it exactly', function (array $subtypes, bool $expected): void {
    audioSeriesTerms(['audio_series::show' => $subtypes]);

    expect(AudioSeries::entrySeriesHasSubtype(audioSeriesEntry(audioSeriesBlueprint(['audio_series']), 'show'), '10'))->toBe($expected);
})->with([
    'the same key' => [['10'], true],
    'a key equal to it only loosely' => [['1e1'], false],
]);

it('reads past a stored series value that is not a slug to a later one that is', function (): void {
    audioSeriesTerms(['audio_series::show' => ['podcast']]);

    expect(AudioSeries::entrySeriesHasSubtype(audioSeriesEntry(audioSeriesBlueprint(['audio_series']), [5, 'show']), 'podcast'))->toBeTrue();
});

it('reads no subtypes from a term whose stored subtype is not a list', function (): void {
    audioSeriesTerms(['audio_series::show' => 'podcast']);

    expect(AudioSeries::subtypesForTermId('audio_series::show'))->toBe([]);
});

it('namespaces each non-empty stored slug and keeps an already-namespaced id', function (): void {
    $ids = new ReflectionMethod(AudioSeries::class, 'seriesTermIds')->invoke(null, audioSeriesEntry(null, ['', 'show', 'audio_series::other', null]));

    expect($ids)->toBe(['audio_series::show', 'audio_series::other']);
});

it('reads the taxonomy handle the host configures', function (): void {
    config()->set('aether-schema.audio_series_taxonomy', 'programs');

    expect(AudioSeries::taxonomy())->toBe('programs');
});

it('falls back to the default taxonomy handle when the host sets none', function (mixed $configured): void {
    config()->set('aether-schema.audio_series_taxonomy', $configured);

    expect(AudioSeries::taxonomy())->toBe('audio_series');
})->with([null, '', 0]);

it('resolves a series on the taxonomy handle the host configures', function (): void {
    config()->set('aether-schema.audio_series_taxonomy', 'programs');
    audioSeriesTerms(['programs::show' => ['podcast']]);
    $entry = audioSeriesEntry(audioSeriesBlueprint(['programs']), 'show');

    expect(AudioSeries::entrySeriesHasSubtype($entry, 'podcast'))->toBeTrue();
});

it('ignores the default taxonomy once the host configures another', function (): void {
    config()->set('aether-schema.audio_series_taxonomy', 'programs');
    Term::shouldReceive('find')->never();
    $entry = audioSeriesEntry(audioSeriesBlueprint(['audio_series']), 'show');

    expect(AudioSeries::entrySeriesHasSubtype($entry, 'podcast'))->toBeFalse();
});

it('reads a series slug held in an augmentation value', function (): void {
    audioSeriesTerms(['audio_series::show' => ['podcast']]);
    $entry = audioSeriesEntry(audioSeriesBlueprint(['audio_series']), new Value('show'));

    expect(AudioSeries::entrySeriesHasSubtype($entry, 'podcast'))->toBeTrue();
});

it('drops empty and non-string subtype options', function (): void {
    audioSeriesTerms(['audio_series::show' => ['', 'podcast', 5, null, 'radio']]);

    expect(AudioSeries::subtypesForTermId('audio_series::show'))->toBe(['podcast', 'radio']);
});

it('reads no subtypes from a term id that resolves to no term', function (): void {
    audioSeriesTerms([]);

    expect(AudioSeries::subtypesForTermId('audio_series::missing'))->toBe([]);
});

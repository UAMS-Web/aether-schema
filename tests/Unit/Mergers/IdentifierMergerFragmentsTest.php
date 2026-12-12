<?php

declare(strict_types=1);

use UAMSWeb\Aether\Schema\Mergers\AhaidMerger;
use UAMSWeb\Aether\Schema\Mergers\CageMerger;
use UAMSWeb\Aether\Schema\Mergers\CmsCertificationNumberMerger;
use UAMSWeb\Aether\Schema\Mergers\DunsMerger;
use UAMSWeb\Aether\Schema\Mergers\EinMerger;
use UAMSWeb\Aether\Schema\Mergers\GlnMerger;
use UAMSWeb\Aether\Schema\Mergers\GoogleCidMerger;
use UAMSWeb\Aether\Schema\Mergers\GoogleScholarAuthorIdMerger;
use UAMSWeb\Aether\Schema\Mergers\GoogleTagManagerContainerIdMerger;
use UAMSWeb\Aether\Schema\Mergers\IpedsMerger;
use UAMSWeb\Aether\Schema\Mergers\Isco08CodeMerger;
use UAMSWeb\Aether\Schema\Mergers\IsicRev4CodeMerger;
use UAMSWeb\Aether\Schema\Mergers\Iso6523CodeMerger;
use UAMSWeb\Aether\Schema\Mergers\LegalEntityIdentifierMerger;
use UAMSWeb\Aether\Schema\Mergers\NaicsMerger;
use UAMSWeb\Aether\Schema\Mergers\NpiMerger;
use UAMSWeb\Aether\Schema\Mergers\OpeIdMerger;
use UAMSWeb\Aether\Schema\Mergers\OrcidMerger;
use UAMSWeb\Aether\Schema\Mergers\PmidMerger;
use UAMSWeb\Aether\Schema\Mergers\PubmedAuthorIdMerger;
use UAMSWeb\Aether\Schema\Mergers\ResearcherIdMerger;
use UAMSWeb\Aether\Schema\Mergers\RxcuiMerger;
use UAMSWeb\Aether\Schema\Mergers\ScopusAuthorIdMerger;
use UAMSWeb\Aether\Schema\Mergers\TickerSymbolMerger;
use UAMSWeb\Aether\Schema\Mergers\UeiMerger;
use UAMSWeb\Aether\Schema\Mergers\VaStationIdMerger;
use UAMSWeb\Aether\Schema\Mergers\VaSubstationIdMerger;
use UAMSWeb\Aether\Shared\Contracts\SchemaIdentifierMergerInterface;

covers(
    AhaidMerger::class,
    CageMerger::class,
    CmsCertificationNumberMerger::class,
    DunsMerger::class,
    EinMerger::class,
    GlnMerger::class,
    GoogleCidMerger::class,
    GoogleScholarAuthorIdMerger::class,
    GoogleTagManagerContainerIdMerger::class,
    IpedsMerger::class,
    Isco08CodeMerger::class,
    IsicRev4CodeMerger::class,
    Iso6523CodeMerger::class,
    LegalEntityIdentifierMerger::class,
    NaicsMerger::class,
    NpiMerger::class,
    OpeIdMerger::class,
    OrcidMerger::class,
    PmidMerger::class,
    PubmedAuthorIdMerger::class,
    ResearcherIdMerger::class,
    RxcuiMerger::class,
    ScopusAuthorIdMerger::class,
    TickerSymbolMerger::class,
    UeiMerger::class,
    VaStationIdMerger::class,
    VaSubstationIdMerger::class,
);

/**
 * Pins every dependency-free identifier merger's source key and fragment whole.
 *
 * Each merger returns a constant fragment with the replicator value passed
 * through, so the fixture holds each class's output for the value `VALUE-1`
 * as the site built it. A strict comparison of the
 * whole array kills every removed or reordered alias, changed label, dropped
 * key and swapped concatenation. `OnetSocOccupationCodeMerger` is not here: it
 * reads the O*NET overview service and has its own test. No container is
 * booted, so each mutant runs in well under a second.
 *
 * @command  vendor/bin/pest tests/Unit/Mergers/IdentifierMergerFragmentsTest.php
 */

/**
 * Read the pinned fragments, keyed by merger short class name.
 *
 * @return array<string, array{sourceKey: string, fragment: array<string, mixed>}> Pinned output per merger.
 */
function pinnedIdentifierMergerFragments(): array
{
    $path = __DIR__.'/../../Fixtures/identifier-merger-fragments.json';
    $json = file_get_contents($path);

    if ($json === false) {
        throw new RuntimeException('Cannot read the pinned fixture: '.$path);
    }

    /** @var array<string, array{sourceKey: string, fragment: array<string, mixed>}> $decoded */
    $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    return $decoded;
}

it('pins every merger in the directory except the O*NET one', function (): void {
    $onDisk = array_map(
        static fn (string $path): string => basename($path, '.php'),
        glob(__DIR__.'/../../../src/Mergers/*Merger.php') ?: [],
    );
    sort($onDisk);

    $pinned = array_keys(pinnedIdentifierMergerFragments());
    $pinned[] = 'OnetSocOccupationCodeMerger';
    sort($pinned);

    expect($pinned)->toHaveCount(28)
        ->and($onDisk)->toBe($pinned);
});

it('reports its pinned source key and builds its pinned fragment', function (string $short): void {
    $pinned = pinnedIdentifierMergerFragments()[$short];

    /** @var class-string<SchemaIdentifierMergerInterface> $class */
    $class = 'UAMSWeb\\Aether\\Schema\\Mergers\\'.$short;
    $merger = new $class;

    expect($merger->sourceKey())->toBe($pinned['sourceKey'])
        ->and($merger->buildFragment('VALUE-1'))->toBe($pinned['fragment']);
})->with(fn (): array => array_keys(pinnedIdentifierMergerFragments()));

it('passes the replicator value through unchanged', function (string $short): void {
    /** @var class-string<SchemaIdentifierMergerInterface> $class */
    $class = 'UAMSWeb\\Aether\\Schema\\Mergers\\'.$short;

    $encoded = json_encode((new $class)->buildFragment('other value'), JSON_THROW_ON_ERROR);

    expect($encoded)->not->toContain('VALUE-1')
        ->and($encoded)->toContain('other value');
})->with(fn (): array => array_keys(pinnedIdentifierMergerFragments()));

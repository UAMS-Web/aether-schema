<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use UAMSWeb\Aether\Schema\Contracts\OccupationOverview;
use UAMSWeb\Aether\Schema\Mergers\IdentifierMergerRegistry;
use UAMSWeb\Aether\Schema\Mergers\OnetSocOccupationCodeMerger;
use UAMSWeb\Aether\Schema\ServiceProvider;
use UAMSWeb\Aether\Schema\Tests\Fixtures\CmsSpecialtyCodeMerger;
use UAMSWeb\Aether\Schema\Tests\Fixtures\HealthCareProviderTaxonomyCodeMerger;
use UAMSWeb\Aether\Shared\Contracts\SchemaIdentifierMergerInterface;

covers(IdentifierMergerRegistry::class);

/**
 * The source keys of the mergers in the order the registry returns them.
 *
 * @return list<string>
 */
function registeredSourceKeys(): array
{
    return array_map(
        static fn (SchemaIdentifierMergerInterface $merger): string => $merger->sourceKey(),
        app(IdentifierMergerRegistry::class)->all()
    );
}

it('is one instance that starts with the add-on mergers', function (): void {
    expect(app(IdentifierMergerRegistry::class))->toBe(app(IdentifierMergerRegistry::class))
        ->and(registeredSourceKeys())->toHaveCount(28);
});

it('returns a merger registered from outside in the order the site used', function (): void {
    $registry = app(IdentifierMergerRegistry::class);
    $registry->register(HealthCareProviderTaxonomyCodeMerger::class);
    $registry->register(CmsSpecialtyCodeMerger::class);
    $registry->register(CmsSpecialtyCodeMerger::class);

    $classes = array_map(class_basename(...), $registry->all());

    expect($classes)->toBe([
        'AhaidMerger',
        'CageMerger',
        'CmsCertificationNumberMerger',
        'CmsSpecialtyCodeMerger',
        'DunsMerger',
        'EinMerger',
        'GlnMerger',
        'GoogleCidMerger',
        'GoogleScholarAuthorIdMerger',
        'GoogleTagManagerContainerIdMerger',
        'HealthCareProviderTaxonomyCodeMerger',
        'IpedsMerger',
        'Isco08CodeMerger',
        'IsicRev4CodeMerger',
        'Iso6523CodeMerger',
        'LegalEntityIdentifierMerger',
        'NaicsMerger',
        'NpiMerger',
        'OnetSocOccupationCodeMerger',
        'OpeIdMerger',
        'OrcidMerger',
        'PmidMerger',
        'PubmedAuthorIdMerger',
        'ResearcherIdMerger',
        'RxcuiMerger',
        'ScopusAuthorIdMerger',
        'TickerSymbolMerger',
        'UeiMerger',
        'VaStationIdMerger',
        'VaSubstationIdMerger',
    ]);
});

it('refuses a class that is not a merger, and names it', function (string $class): void {
    expect(static fn () => app(IdentifierMergerRegistry::class)->register($class))
        ->toThrow(InvalidArgumentException::class, $class.' does not implement '.SchemaIdentifierMergerInterface::class);
})->with([stdClass::class, 'No\\Such\\Merger', SchemaIdentifierMergerInterface::class]);

it('gives the O*NET merger the overview the host binds', function (): void {
    app()->instance(OccupationOverview::class, new class implements OccupationOverview
    {
        public function overview(string $socCode): array
        {
            return ['title' => 'Civil Engineers'];
        }
    });

    expect(app(OnetSocOccupationCodeMerger::class)->buildFragment('17-2051.00'))
        ->toHaveKey('occupationalCategory.name', 'Civil Engineers');
});

it('builds the O*NET merger without a name when the host binds nothing', function (): void {
    expect(app(OnetSocOccupationCodeMerger::class)->buildFragment('17-2051.00'))
        ->not->toHaveKey('occupationalCategory.name');
});

it('fails loudly when the container gives something else for a merger', function (): void {
    app()->bind(CmsSpecialtyCodeMerger::class, static fn (): stdClass => new stdClass);
    app(IdentifierMergerRegistry::class)->register(CmsSpecialtyCodeMerger::class);

    app(IdentifierMergerRegistry::class)->all();
})->throws(UnexpectedValueException::class, 'The container did not give an identifier merger for '.CmsSpecialtyCodeMerger::class);

it('counts a class once however its name is spelled', function (): void {
    $registry = app(IdentifierMergerRegistry::class);
    $registry->register(CmsSpecialtyCodeMerger::class);
    $registry->register('\\'.CmsSpecialtyCodeMerger::class);
    $registry->register(strtoupper(CmsSpecialtyCodeMerger::class));

    expect($registry->all())->toHaveCount(29);
});

it('binds the registry in register(), before any provider boots', function (): void {
    $application = new Application;
    $application->instance('config', new Repository);

    new ServiceProvider($application)->register();

    expect($application->isShared(IdentifierMergerRegistry::class))->toBeTrue();
});

<?php

declare(strict_types=1);

use Mockery\MockInterface;
use UAMSWeb\Aether\Schema\Contracts\OccupationOverview;
use UAMSWeb\Aether\Schema\Mergers\OnetSocOccupationCodeMerger;

covers(OnetSocOccupationCodeMerger::class);

/**
 * Pins OnetSocOccupationCodeMerger's whole fragment for each overview shape.
 *
 * The fixture holds the fragment for the value `VALUE-1` with no overview available. The overview contract is mocked: an overview adds `name`, and a description
 * adds `description`, to the CategoryCode, and nothing else changes.
 *
 * @command  vendor/bin/pest tests/Unit/Mergers/OnetSocOccupationCodeMergerTest.php
 */

/**
 * Read the fragment pinned for the no-overview case.
 *
 * @return array{sourceKey: string, fragment: array<string, mixed>} Pinned source key and fragment.
 */
function pinnedOnetSocMergerFragment(): array
{
    $path = __DIR__.'/../../Fixtures/onet-soc-merger-fragment.json';
    $json = file_get_contents($path);

    if ($json === false) {
        throw new RuntimeException('Cannot read the pinned fixture: '.$path);
    }

    /** @var array{sourceKey: string, fragment: array<string, mixed>} $decoded */
    $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    return $decoded;
}

/**
 * Build the merger over a mocked overview service that answers once for `VALUE-1`.
 *
 * @param  array{title: string, description?: string}|null  $overview  What the service returns.
 * @return OnetSocOccupationCodeMerger The merger under test.
 */
function onetSocMergerReturning(?array $overview): OnetSocOccupationCodeMerger
{
    /** @var OccupationOverview&MockInterface $service */
    $service = Mockery::mock(OccupationOverview::class);
    $service->shouldReceive('overview')->once()->with('VALUE-1')->andReturn($overview);

    return new OnetSocOccupationCodeMerger($service);
}

/**
 * Verify the mocked overview call counts; no booted test case does it here.
 */
afterEach(function (): void {
    Mockery::close();
});

it('reports the onet_soc_occupation_code source key', function (): void {
    /** @var OccupationOverview&MockInterface $service */
    $service = Mockery::mock(OccupationOverview::class);
    $service->shouldNotReceive('overview');

    expect(new OnetSocOccupationCodeMerger($service)->sourceKey())
        ->toBe(pinnedOnetSocMergerFragment()['sourceKey']);
});

it('builds the pinned fragment when no overview is available', function (): void {
    expect(onetSocMergerReturning(null)->buildFragment('VALUE-1'))
        ->toBe(pinnedOnetSocMergerFragment()['fragment']);
});

it('adds the overview title as the CategoryCode name', function (): void {
    $expected = pinnedOnetSocMergerFragment()['fragment'];
    /** @var array<string, mixed> $category */
    $category = $expected['occupationalCategory'];
    $category['name'] = 'Civil Engineers';
    $expected['occupationalCategory'] = $category;

    expect(onetSocMergerReturning(['title' => 'Civil Engineers'])->buildFragment('VALUE-1'))
        ->toBe($expected);
});

it('adds the overview description after the name', function (): void {
    $expected = pinnedOnetSocMergerFragment()['fragment'];
    /** @var array<string, mixed> $category */
    $category = $expected['occupationalCategory'];
    $category['name'] = 'Civil Engineers';
    $category['description'] = 'Perform engineering duties.';
    $expected['occupationalCategory'] = $category;

    expect(onetSocMergerReturning([
        'title' => 'Civil Engineers',
        'description' => 'Perform engineering duties.',
    ])->buildFragment('VALUE-1'))->toBe($expected);
});

it('carries the code and no name or description when the host binds no overview', function (): void {
    expect((new OnetSocOccupationCodeMerger)->buildFragment('VALUE-1'))
        ->toBe(pinnedOnetSocMergerFragment()['fragment']);
});

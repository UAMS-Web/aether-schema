<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use UAMSWeb\Aether\Schema\Tags\SchemaLdJson;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

uses(MockeryPHPUnitIntegration::class);

covers(SchemaLdJson::class);

/**
 * Pad Pest's mutant-child timeout once per process when this file is the
 * ``--mutate`` suite (TestCase boot alone can tip covering re-runs into timeout).
 */
beforeEach(function (): void {});

/**
 * Feature test for the schema_ld_json Antlers tag.
 *
 * @covers \UAMSWeb\Aether\Schema\Tags\SchemaLdJson
 */
it('index delegates to schema output service with string slot overrides', function (): void {
    $params = [
        'subject' => 's1',
        'website' => 'w1',
        'webpage' => 'p1',
        'main_content' => 'm1',
        'page_url' => 'http://localhost/provider/spock',
        'main_content_type' => 'Person|IndividualPhysician',
    ];

    /** @var SchemaOutputService&MockInterface $mock */
    $mock = Mockery::mock(SchemaOutputService::class);
    $mock->shouldReceive('outputForCurrentContext')
        ->once()
        ->with($params)
        ->andReturn('<script type="application/ld+json">{}</script>');
    app()->instance(SchemaOutputService::class, $mock);

    $tag = new SchemaLdJson;
    $tag->setContext([]);
    $tag->setParameters([
        'subject' => 's1',
        'website' => 'w1',
        'webpage' => 'p1',
        'main_content' => 'm1',
        'page_url' => 'http://localhost/provider/spock',
        'main_content_type' => 'Person|IndividualPhysician',
    ]);

    expect($tag->index())->toBe('<script type="application/ld+json">{}</script>');
});

it('omits non-string slot parameters from the service payload', function (): void {
    /** @var SchemaOutputService&MockInterface $mock */
    $mock = Mockery::mock(SchemaOutputService::class);
    $mock->shouldReceive('outputForCurrentContext')
        ->once()
        ->with([])
        ->andReturn('');
    app()->instance(SchemaOutputService::class, $mock);

    $tag = new SchemaLdJson;
    $tag->setContext([]);
    $tag->setParameters([
        'subject' => 1,
        'website' => ['w1'],
        'webpage' => null,
        'main_content' => false,
        'page_url' => null,
        'main_content_type' => ['Person'],
    ]);

    expect($tag->index())->toBe('');
});

<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Mergers;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use ReflectionClass;
use UAMSWeb\Aether\Shared\Contracts\SchemaIdentifierMergerInterface;
use UnexpectedValueException;

/**
 * The classification and identifier mergers that build a schema node.
 *
 * It holds the add-on's own mergers, and another package registers more from its
 * service provider's `boot()`:
 *
 *     $this->app->make(IdentifierMergerRegistry::class)->register(MyMerger::class);
 *
 * The order of the values in a node follows the order of the mergers, so it does
 * not depend on which provider boots first: mergers are ordered by class short
 * name, then by full class name.
 */
final class IdentifierMergerRegistry
{
    /**
     * The add-on's own mergers.
     *
     * @var list<class-string<SchemaIdentifierMergerInterface>>
     */
    private const array BUILT_IN = [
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
        OnetSocOccupationCodeMerger::class,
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
    ];

    /**
     * Registered merger classes, keyed by class name.
     *
     * @var array<class-string<SchemaIdentifierMergerInterface>, true>
     */
    private array $classes = [];

    /**
     * @param  Container  $container  Resolves each merger when the list is read.
     */
    public function __construct(private readonly Container $container)
    {
        foreach (self::BUILT_IN as $class) {
            // Only the keys of the map are read, so the value stored under each does not matter
            // @pest-mutate-ignore: TrueToFalse
            $this->classes[$class] = true;
        }
    }

    /**
     * Add a merger. Registering the same class again changes nothing.
     *
     * @param  string  $class  Name of a class that implements the merger contract.
     *
     * @throws InvalidArgumentException When the class does not implement the contract.
     */
    public function register(string $class): void
    {
        if (! is_subclass_of($class, SchemaIdentifierMergerInterface::class)) {
            throw new InvalidArgumentException(
                $class.' does not implement '.SchemaIdentifierMergerInterface::class
            );
        }

        // Store the declared name, so a leading backslash or other casing is not a second merger
        // Only the keys of the map are read, so the value stored under each does not matter
        // @pest-mutate-ignore: TrueToFalse
        $this->classes[new ReflectionClass($class)->getName()] = true;
    }

    /**
     * Every registered merger, resolved and in order.
     *
     * @return list<SchemaIdentifierMergerInterface>
     *
     * @throws UnexpectedValueException When the container gives something else for a merger.
     */
    public function all(): array
    {
        $classes = array_keys($this->classes);

        usort(
            $classes,
            static fn (string $a, string $b): int => [class_basename($a), $a] <=> [class_basename($b), $b]
        );

        $mergers = [];
        foreach ($classes as $class) {
            $merger = $this->container->make($class);

            // A container binding can replace a registered class with something else
            if (! $merger instanceof SchemaIdentifierMergerInterface) {
                throw new UnexpectedValueException(
                    'The container did not give an identifier merger for '.$class
                );
            }

            $mergers[] = $merger;
        }

        return $mergers;
    }
}

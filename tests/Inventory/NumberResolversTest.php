<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use PHPUnit\Framework\TestCase;
use TeacherOS\Modules\Inventory\NumberResolver;
use TeacherOS\Modules\Inventory\NumberResolvers;
use TeacherOS\Shared\Extension\ExtensionPoints;

/** Der Erweiterungspunkt der Nummernsuche (Tickets #86, #88) als Instanz, ohne Datenbank und ohne HTTP. */
final class NumberResolversTest extends TestCase
{
    private static function resolver(string $kind): NumberResolver
    {
        return new class ($kind) implements NumberResolver {
            public function __construct(private readonly string $kind)
            {
            }

            public function kind(): string
            {
                return $this->kind;
            }

            public function resolve(string $accountId, string $ownerId): ?array
            {
                return ['kind' => $this->kind, 'owner' => $ownerId];
            }
        };
    }

    public function testOhneAnmeldungKenntKeineArtEinenAufloeser(): void
    {
        $this->assertNull((new NumberResolvers())->forKind('item'));
    }

    public function testDerAufloeserWirdNachSeinerArtGefunden(): void
    {
        $resolvers = new NumberResolvers();
        $item = self::resolver('item');
        $copy = self::resolver('copy');
        $resolvers->register($item);
        $resolvers->register($copy);

        $this->assertSame($item, $resolvers->forKind('item'));
        $this->assertSame($copy, $resolvers->forKind('copy'));
        $this->assertNull($resolvers->forKind('stock'));
    }

    public function testBeiZweiAufloesernDerselbenArtGewinntDerErsteAngemeldete(): void
    {
        $resolvers = new NumberResolvers();
        $first = self::resolver('copy');
        $resolvers->register($first);
        $resolvers->register(self::resolver('copy'));

        $this->assertSame($first, $resolvers->forKind('copy'));
    }

    public function testErweiterungspunkteSindProInstanz(): void
    {
        $one = new ExtensionPoints();
        $one->get(NumberResolvers::class)->register(self::resolver('item'));

        $this->assertNotNull($one->get(NumberResolvers::class)->forKind('item'));
        $this->assertNull((new ExtensionPoints())->get(NumberResolvers::class)->forKind('item'));
    }
}

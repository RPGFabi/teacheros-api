<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use PHPUnit\Framework\TestCase;
use TeacherOS\Modules\Inventory\ItemLinkGuard;
use TeacherOS\Modules\Inventory\ItemLinkGuards;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Extension\ExtensionPoints;

/** Der Erweiterungspunkt „Einzelstück löschen“ (Tickets #86 bis #89) als Instanz, ohne Datenbank und ohne HTTP. */
final class ItemLinkGuardsTest extends TestCase
{
    /** @param list<string> $linkedItemIds */
    private static function guard(string $label, array $linkedItemIds): ItemLinkGuard
    {
        return new class ($label, $linkedItemIds) implements ItemLinkGuard {
            /** @param list<string> $linked */
            public function __construct(private readonly string $label, private readonly array $linked)
            {
            }

            public function label(): string
            {
                return $this->label;
            }

            public function isLinked(string $itemId): bool
            {
                return in_array($itemId, $this->linked, true);
            }
        };
    }

    public function testOhneAnmeldungIstEinEinzelstueckUnverknuepftUndLaesstSichLoeschen(): void
    {
        $guards = new ItemLinkGuards();

        $this->assertSame([], $guards->linksOf('i1'));
        $guards->assertDeletable('i1');
        $this->addToAssertionCount(1);
    }

    public function testLinksOfNenntAlleVerknuepfungenInDerReihenfolgeDerAnmeldung(): void
    {
        $guards = new ItemLinkGuards();
        $guards->register(self::guard('Schäden', ['i1', 'i2']));
        $guards->register(self::guard('Ausleihen', ['i2']));

        $this->assertSame(['Schäden'], $guards->linksOf('i1'));
        $this->assertSame(['Schäden', 'Ausleihen'], $guards->linksOf('i2'));
        $this->assertSame([], $guards->linksOf('i3'));
    }

    public function testEinVerknuepftesEinzelstueckLaesstSichNichtLoeschenDieMeldungNenntDieVerknuepfungenUndRaetAustragen(): void
    {
        $guards = new ItemLinkGuards();
        $guards->register(self::guard('Schäden', ['i1']));
        $guards->register(self::guard('Ausleihen', ['i1']));

        try {
            $guards->assertDeletable('i1');
            $this->fail('item_linked erwartet');
        } catch (CodedException $e) {
            $this->assertSame('item_linked', $e->errorCode);
            $this->assertSame(409, $e->getHttpCode());
            $this->assertStringContainsString('Das Einzelstück ist verknüpft (Schäden, Ausleihen)', $e->getMessage());
            $this->assertStringContainsString('austragen', $e->getMessage());
        }
        $guards->assertDeletable('i9');
        $this->addToAssertionCount(1);
    }

    public function testErweiterungspunkteSindProInstanz(): void
    {
        $one = new ExtensionPoints();
        $one->get(ItemLinkGuards::class)->register(self::guard('Schäden', ['i1']));

        $this->assertSame(['Schäden'], $one->get(ItemLinkGuards::class)->linksOf('i1'));
        $this->assertSame([], (new ExtensionPoints())->get(ItemLinkGuards::class)->linksOf('i1'));
    }
}

<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Inventory;

use PHPUnit\Framework\TestCase;
use TeacherOS\Modules\Inventory\ItemDiscardGuard;
use TeacherOS\Modules\Inventory\ItemDiscardGuards;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Extension\ExtensionPoints;

/** Der Erweiterungspunkt „Einzelstück austragen“ (Ticket #89) als Instanz, ohne Datenbank und ohne HTTP. */
final class ItemDiscardGuardsTest extends TestCase
{
    /** Ein Wächter, der das Austragen der genannten Einzelstücke mit dem Code verbietet und die Fragen mitschreibt. */
    private static function guard(string $code, array $blocked, array &$asked): ItemDiscardGuard
    {
        return new class ($code, $blocked, $asked) implements ItemDiscardGuard {
            /** @param list<string> $blocked @param list<string> $asked */
            public function __construct(private readonly string $code, private readonly array $blocked, private array &$asked)
            {
            }

            public function assertDiscardable(string $itemId): void
            {
                $this->asked[] = $this->code . ':' . $itemId;
                if (in_array($itemId, $this->blocked, true)) {
                    throw new CodedException($this->code, 409, 'Nicht austragbar: ' . $this->code);
                }
            }
        };
    }

    public function testOhneAnmeldungDarfJedesEinzelstueckAusgetragenWerden(): void
    {
        (new ItemDiscardGuards())->assertDiscardable('i1');

        $this->addToAssertionCount(1);
    }

    public function testEinWaechterOhneEinwandLaesstDasAustragenZu(): void
    {
        $asked = [];
        $guards = new ItemDiscardGuards();
        $guards->register(self::guard('item_on_loan', ['i2'], $asked));

        $guards->assertDiscardable('i1');

        $this->assertSame(['item_on_loan:i1'], $asked);
    }

    public function testDerErsteEinwandGewinntUndDieFolgendenWerdenNichtMehrGefragt(): void
    {
        $asked = [];
        $guards = new ItemDiscardGuards();
        $guards->register(self::guard('first', ['i1'], $asked));
        $guards->register(self::guard('second', ['i1'], $asked));

        try {
            $guards->assertDiscardable('i1');
            $this->fail('first erwartet');
        } catch (CodedException $e) {
            $this->assertSame(['first', 409], [$e->errorCode, $e->getHttpCode()]);
        }
        $this->assertSame(['first:i1'], $asked, 'gefragt wird in der Reihenfolge der Anmeldung, der erste Einwand beendet die Prüfung');
    }

    public function testErweiterungspunkteSindProInstanz(): void
    {
        $asked = [];
        $one = new ExtensionPoints();
        $one->get(ItemDiscardGuards::class)->register(self::guard('item_on_loan', ['i1'], $asked));

        try {
            $one->get(ItemDiscardGuards::class)->assertDiscardable('i1');
            $this->fail('item_on_loan erwartet');
        } catch (CodedException $e) {
            $this->assertSame('item_on_loan', $e->errorCode);
        }
        (new ExtensionPoints())->get(ItemDiscardGuards::class)->assertDiscardable('i1');
        $this->addToAssertionCount(1);
    }
}

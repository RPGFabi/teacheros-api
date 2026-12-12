<?php

declare(strict_types=1);

namespace TeacherOS\Tests\Modules;

use PHPUnit\Framework\TestCase;
use TeacherOS\Shared\Modules\ModuleCatalog;

/**
 * Modulverzeichnis (Source of Truth 4.5). Inventar und Einkauf sind ein gemeinsames Modul mit der bestehenden Kennung
 * `inventory` (17.19, Ticket #121); bestehende Freigaben bleiben damit gueltig, ein zweites Einkaufsmodul gibt es nicht.
 */
final class ModuleCatalogTest extends TestCase
{
    public function testInventarUndEinkaufSindEinModulMitDerBestehendenKennung(): void
    {
        $inventory = array_values(array_filter(ModuleCatalog::entries(), static fn (array $e): bool => $e['id'] === ModuleCatalog::INVENTORY));

        $this->assertSame('inventory', ModuleCatalog::INVENTORY);
        $this->assertSame([['id' => 'inventory', 'name' => 'Inventar und Einkauf']], $inventory);
        $this->assertContains('inventory', ModuleCatalog::switchable());
    }

    public function testKeinEigenesEinkaufsmodul(): void
    {
        foreach (['purchasing', 'purchase', 'procurement', 'einkauf'] as $id) {
            $this->assertFalse(ModuleCatalog::exists($id), $id);
        }
        $this->assertSame(
            ['core', 'observe', 'grade', 'class', 'attendance', 'connect', 'forms', 'finance', 'planner', 'substitute', 'inventory'],
            ModuleCatalog::all()
        );
    }
}

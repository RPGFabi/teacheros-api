<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Erweiterungspunkt des Austragens eines Einzelstuecks (Ticket #89): Eine Stufe, die ein Einzelstueck am Austragen hindert, solange
 * es gebraucht wird (ein ausgeliehenes Exemplar), meldet sich bei {@see ItemDiscardGuards} an. Gefragt wird in der Transaktion des
 * Austragens, wenn das Einzelstueck schon gesperrt ist. Das Austragen mit Grund durch den Dienst der Stufe selbst (Verlust einer
 * Ausleihe) geht nicht durch diese Pruefung.
 */
interface ItemDiscardGuard
{
    /** @throws CodedException 409, wenn das Einzelstueck nicht ausgetragen werden darf */
    public function assertDiscardable(string $itemId): void;
}

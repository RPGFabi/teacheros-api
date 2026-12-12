<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

/**
 * Eine Buchung im Buchungsjournal eines Bestands (Ticket #86): Art (`receipt`, `correction`, `discard`, ab Stufe 2 auch
 * `withdrawal`), Aenderung der Menge mit Vorzeichen, Stand danach, Tag, Grund, Konto und Zeitpunkt. Buchungen werden nie geaendert.
 */
final class StockEntry
{
    public function __construct(
        public readonly int $id,
        public readonly string $kind,
        public readonly Quantity $change,
        public readonly Quantity $resulting,
        public readonly string $day,
        public readonly ?string $reason,
        public readonly string $accountId,
        public readonly string $recordedAt,
    ) {
    }

    /**
     * @param array<string,string>|null $loginNames Anmeldename nach Konto-Kennung; null: das Konto nennen wir nicht (nur Verantwortliche und die
     *     Verwaltung erfahren, wer gebucht hat), `account` ist dann null
     * @return array<string,mixed>
     */
    public function toArray(?array $loginNames = []): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'quantity' => $this->change->toString(),
            'resulting_quantity' => $this->resulting->toString(),
            'day' => $this->day,
            'reason' => $this->reason,
            'account' => $loginNames === null ? null : ['id' => $this->accountId, 'login_name' => $loginNames[$this->accountId] ?? ''],
            'recorded_at' => $this->recordedAt,
        ];
    }
}

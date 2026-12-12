<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Guardians;

use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Text\Text;

/**
 * Kontaktdaten einer Person (Ticket #100): beliebig viele Telefonnummern, je mit Bezeichnung (`mobile`, `home`, `work`), und hoechstens
 * eine Postadresse. Beides ist freiwillig und haengt an der Person, wird also auch bei mehreren Kindern nur einmal gepflegt. Ins Audit
 * gelangen weder Nummern noch Adressen.
 */
final class ContactDetails
{
    public const LABELS = ['mobile', 'home', 'work'];
    public const MAX_PHONES = 10;

    /**
     * @param list<array{label:string,number:string}> $phones
     * @param array{street:string,postal_code:string,city:string}|null $address
     */
    public function __construct(public readonly array $phones, public readonly ?array $address)
    {
    }

    /**
     * JSON: `{"phones": [{"label": "mobile", "number": "..."}], "address": {"street": "...", "postal_code": "...", "city": "..."} | null}`.
     * Ersetzt die bisherigen Kontaktdaten ganz.
     *
     * @throws CodedException `invalid_request` (400)
     */
    public static function fromInput(mixed $phones, mixed $address): self
    {
        if ($phones !== null && (!is_array($phones) || !array_is_list($phones))) {
            throw new CodedException('invalid_request', 400, 'Bitte die Telefonnummern als Liste angeben (phones).');
        }
        $phones ??= [];
        if (count($phones) > self::MAX_PHONES) {
            throw new CodedException('invalid_request', 400, 'Bitte höchstens ' . self::MAX_PHONES . ' Telefonnummern angeben.');
        }
        $list = [];
        foreach ($phones as $phone) {
            if (!is_array($phone) || !in_array($phone['label'] ?? null, self::LABELS, true)) {
                throw new CodedException('invalid_request', 400, 'Bitte jede Telefonnummer mit der Bezeichnung mobile, home oder work angeben.');
            }
            $list[] = ['label' => $phone['label'], 'number' => self::phoneNumber($phone['number'] ?? null)];
        }
        if ($address !== null && !is_array($address)) {
            throw new CodedException('invalid_request', 400, 'Bitte die Postadresse mit street, postal_code und city angeben oder null.');
        }
        return new self($list, $address === null ? null : [
            'street' => self::text($address['street'] ?? null, 120, 'die Straße mit Hausnummer'),
            'postal_code' => self::text($address['postal_code'] ?? null, 10, 'die Postleitzahl'),
            'city' => self::text($address['city'] ?? null, 80, 'den Ort'),
        ]);
    }

    /**
     * Eine Telefonnummer: 3 bis 30 Zeichen aus Ziffern, Leerzeichen und `+ ( ) / -`, mit mindestens drei Ziffern.
     *
     * @throws CodedException `invalid_request` (400)
     */
    public static function phoneNumber(mixed $value): string
    {
        $clean = is_string($value) ? Text::clean($value) : '';
        if (mb_strlen($clean) > 30 || preg_match('/^\+?[0-9 ()\/-]+$/', $clean) !== 1 || preg_match_all('/[0-9]/', $clean) < 3) {
            throw new CodedException('invalid_request', 400, 'Bitte die Telefonnummer mit 3 bis 30 Zeichen aus Ziffern, Leerzeichen und + ( ) / - angeben.');
        }
        return $clean;
    }

    /** @throws CodedException `invalid_request` (400) */
    public static function text(mixed $value, int $max, string $what): string
    {
        $clean = is_string($value) ? Text::clean($value) : '';
        if ($clean === '' || mb_strlen($clean) > $max) {
            throw new CodedException('invalid_request', 400, "Bitte {$what} mit 1 bis {$max} Zeichen angeben.");
        }
        return $clean;
    }

    /** @return array{phones:list<array{label:string,number:string}>,address:array{street:string,postal_code:string,city:string}|null} */
    public function toArray(): array
    {
        return ['phones' => $this->phones, 'address' => $this->address];
    }
}

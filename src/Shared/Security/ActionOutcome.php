<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Security;

use TeacherOS\Shared\Exceptions\CodedException;

/**
 * Ob der Betrachter eine Aktion ausfuehren darf, wie die Lesesichten es melden: `allowed`, bei einem Nein `code` und `reason`
 * aus derselben Ablehnung, die der Schreibweg werfen wuerde.
 */
final class ActionOutcome
{
    /** @return array{allowed:bool,code:?string,reason:?string} */
    public static function of(?CodedException $refusal): array
    {
        return ['allowed' => $refusal === null, 'code' => $refusal?->errorCode, 'reason' => $refusal?->getMessage()];
    }
}

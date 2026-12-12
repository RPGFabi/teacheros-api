<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use TeacherOS\Shared\Extension\GuardRegistry;

/** Erweiterungspunkt der Nummernsuche (Muster {@see GuardRegistry}): sammelt die {@see NumberResolver} der Traeger-Arten. */
final class NumberResolvers extends GuardRegistry
{
    public function register(NumberResolver $resolver): void
    {
        $this->add($resolver);
    }

    public function forKind(string $kind): ?NumberResolver
    {
        foreach ($this->guards() as $resolver) {
            if ($resolver instanceof NumberResolver && $resolver->kind() === $kind) {
                return $resolver;
            }
        }
        return null;
    }
}

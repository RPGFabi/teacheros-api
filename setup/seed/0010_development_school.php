<?php

declare(strict_types=1);

use Hoelzle\Core\Config\Config;
use TeacherOS\Development\TestDataGenerator;
use TeacherOS\Development\TestDataOptions;

// n8n fuehrt nach den Migrationen --mode=seed aus. Niemals selbst Datenbanken leeren.
$options = TestDataOptions::parse(['--seed=' . Config::getString('TEST_DATA_SEED', '22')]);
$counts = (new TestDataGenerator())->generate($options);
echo 'Entwicklungsschule erstellt: ' . $counts['classes'] . ' Klassen, ' . $counts['teachers'] . ' aktive Lehrkraefte, '
    . $counts['students'] . ' synthetische SuS, ' . $counts['book_loans'] . " Beispielausleihen.\n";

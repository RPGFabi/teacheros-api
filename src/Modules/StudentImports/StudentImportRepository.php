<?php

declare(strict_types=1);

namespace TeacherOS\Modules\StudentImports;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt die Tabelle `student_imports`: Pruefsummen und Anzahlen, nie Inhalte der Datei. */
final class StudentImportRepository
{
    public function insert(string $id, string $fileHash, string $planHash): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `student_imports` (`id`, `file_hash`, `plan_hash`) VALUES (:id, :file, :plan)')
            ->execute(['id' => $id, 'file' => $fileHash, 'plan' => $planHash]);
    }

    /** @return array<string,mixed>|null der Import, fuer die laufende Transaktion gesperrt */
    public function lock(string $id): ?array
    {
        $stmt = DB::getInstance()->prepare('SELECT * FROM `student_imports` WHERE `id` = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @param array{created:int,changed:int,unchanged:int,skipped:int} $counts */
    public function commit(string $id, array $counts): void
    {
        DB::getInstance()->prepare(
            'UPDATE `student_imports` SET `committed_at` = CURRENT_TIMESTAMP(6), `created_count` = :created, `changed_count` = :changed,
             `unchanged_count` = :unchanged, `skipped_count` = :skipped WHERE `id` = :id'
        )->execute(['id' => $id, ...$counts]);
    }

    /** Wurde eine Datei mit genau diesem Inhalt schon uebernommen? */
    public function wasCommitted(string $fileHash): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT 1 FROM `student_imports` WHERE `file_hash` = :file AND `committed_at` IS NOT NULL LIMIT 1');
        $stmt->execute(['file' => $fileHash]);
        return $stmt->fetchColumn() !== false;
    }
}

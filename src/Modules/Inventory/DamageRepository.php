<?php

declare(strict_types=1);

namespace TeacherOS\Modules\Inventory;

use Hoelzle\Core\Database\DB;

/** Liest und schreibt `inventory_damages`. Regeln liegen nicht hier. */
final class DamageRepository
{
    private const SELECT = 'SELECT d.`id`, d.`area_id`, d.`subject_kind`, d.`subject_id`, d.`loan_id`, d.`description`, d.`reported_on`, d.`reported_by`, d.`repaired_on`, d.`repaired_by`, i.`number` AS subject_number, i.`name` AS subject_name, ln.`student_id` FROM `inventory_damages` d LEFT JOIN `inventory_items` i ON d.`subject_kind` = \'item\' AND i.`id` = d.`subject_id` LEFT JOIN `inventory_loans` ln ON ln.`id` = d.`loan_id`';

    public function find(string $id, LockMode $lock = LockMode::None): ?Damage
    {
        $stmt = DB::getInstance()->prepare(self::SELECT . ' WHERE d.`id` = :id' . $lock->sql());
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : self::damage($row);
    }

    /**
     * Eine Seite der Schaeden in den erlaubten Bereichen, die neueste Meldung zuerst. Jeder Suchbegriff muss im Text oder im Namen
     * oder der Nummer des Einzelstuecks vorkommen. `$status` ist `open`, `repaired` oder null (alle).
     *
     * @param list<string> $areaIds nur diese Bereiche (leer: nichts)
     * @param list<string> $terms
     * @param list<string> $loanAreaIds die Bereiche, in denen das Konto Ausleihen sehen darf: Schaeden, die an einer Ausleihe haengen, erscheinen nur dort (Ticket #89)
     * @return list<Damage>
     */
    public function page(array $areaIds, array $terms, ?string $status, ?string $itemId, int $limit, int $offset, array $loanAreaIds = []): array
    {
        [$where, $params] = self::filter($areaIds, $terms, $status, $itemId, $loanAreaIds);
        $stmt = DB::getInstance()->prepare(self::SELECT . " WHERE {$where} ORDER BY d.`reported_on` DESC, d.`created_at` DESC, d.`id` DESC LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        return array_map(self::damage(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @param list<string> $areaIds @param list<string> $terms @param list<string> $loanAreaIds */
    public function count(array $areaIds, array $terms, ?string $status, ?string $itemId, array $loanAreaIds = []): int
    {
        [$where, $params] = self::filter($areaIds, $terms, $status, $itemId, $loanAreaIds);
        $stmt = DB::getInstance()->prepare('SELECT COUNT(*) FROM `inventory_damages` d LEFT JOIN `inventory_items` i ON d.`subject_kind` = \'item\' AND i.`id` = d.`subject_id` WHERE ' . $where);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Die Schaeden, die in einer Ausleihe entstanden (Ticket #89), die aeltesten zuerst. Ohne Pruefung des Zugriffs: das tut die
     * Ausleihe.
     *
     * @return list<Damage>
     */
    public function forLoan(string $loanId): array
    {
        $stmt = DB::getInstance()->prepare(self::SELECT . ' WHERE d.`loan_id` = :loan ORDER BY d.`created_at`, d.`id`');
        $stmt->execute(['loan' => $loanId]);
        return array_map(self::damage(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Die Schaeden mehrerer Ausleihen, je Ausleihe die aeltesten zuerst. Ohne Pruefung des Zugriffs.
     *
     * @param list<string> $loanIds
     * @return list<Damage>
     */
    public function forLoans(array $loanIds): array
    {
        if ($loanIds === []) {
            return [];
        }
        $stmt = DB::getInstance()->prepare(self::SELECT . ' WHERE d.`loan_id` IN (' . implode(',', array_fill(0, count($loanIds), '?')) . ') ORDER BY d.`created_at`, d.`id`');
        $stmt->execute($loanIds);
        return array_map(self::damage(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function insert(string $id, string $areaId, string $subjectKind, string $subjectId, ?string $loanId, string $description, string $day, string $accountId): void
    {
        DB::getInstance()
            ->prepare('INSERT INTO `inventory_damages` (`id`, `area_id`, `subject_kind`, `subject_id`, `loan_id`, `description`, `reported_on`, `reported_by`) VALUES (:id, :area, :kind, :subject, :loan, :description, :day, :account)')
            ->execute(['id' => $id, 'area' => $areaId, 'kind' => $subjectKind, 'subject' => $subjectId, 'loan' => $loanId, 'description' => $description, 'day' => $day, 'account' => $accountId]);
    }

    public function markRepaired(string $id, string $day, string $accountId): void
    {
        DB::getInstance()->prepare('UPDATE `inventory_damages` SET `repaired_on` = :day, `repaired_by` = :account WHERE `id` = :id')->execute(['id' => $id, 'day' => $day, 'account' => $accountId]);
    }

    /** Gab es je einen Schaden an diesem Traeger (auch einen reparierten)? */
    public function existsFor(string $subjectKind, string $subjectId): bool
    {
        $stmt = DB::getInstance()->prepare('SELECT EXISTS(SELECT 1 FROM `inventory_damages` WHERE `subject_kind` = :kind AND `subject_id` = :id)');
        $stmt->execute(['kind' => $subjectKind, 'id' => $subjectId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * @param list<string> $areaIds
     * @param list<string> $terms
     * @param list<string> $loanAreaIds
     * @return array{0:string,1:list<mixed>}
     */
    private static function filter(array $areaIds, array $terms, ?string $status, ?string $itemId, array $loanAreaIds): array
    {
        if ($areaIds === []) {
            return ['0 = 1', []];
        }
        $where = ['d.`area_id` IN (' . implode(',', array_fill(0, count($areaIds), '?')) . ')'];
        $params = $areaIds;
        // Ein Schaden, der an einer Ausleihe haengt, kann die Schueler/in nennen: nur wer die Ausleihen des Bereichs sehen darf, sieht ihn.
        if ($loanAreaIds === []) {
            $where[] = 'd.`loan_id` IS NULL';
        } else {
            $where[] = '(d.`loan_id` IS NULL OR d.`area_id` IN (' . implode(',', array_fill(0, count($loanAreaIds), '?')) . '))';
            array_push($params, ...$loanAreaIds);
        }
        if ($status !== null) {
            $where[] = $status === 'repaired' ? 'd.`repaired_on` IS NOT NULL' : 'd.`repaired_on` IS NULL';
        }
        if ($itemId !== null) {
            $where[] = 'd.`subject_kind` = \'item\' AND d.`subject_id` = ?';
            $params[] = $itemId;
        }
        foreach ($terms as $term) {
            $where[] = '(d.`description` LIKE ? OR i.`name` LIKE ? OR i.`number` LIKE ?)';
            array_push($params, Page::like($term), Page::like($term), Page::like($term));
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string,mixed> $r */
    private static function damage(array $r): Damage
    {
        return new Damage($r['id'], $r['area_id'], $r['subject_kind'], $r['subject_id'], $r['loan_id'], $r['description'], $r['reported_on'], $r['reported_by'], $r['repaired_on'], $r['repaired_by'], $r['subject_number'], $r['subject_name'], $r['student_id']);
    }
}

<?php

declare(strict_types=1);

namespace TeacherOS\Development;

use Hoelzle\Core\Config\Config;
use Hoelzle\Core\Database\DB;
use TeacherOS\Modules\ClassLeaders\ClassLeaderKind;
use TeacherOS\Modules\ClassMemberships\ClassMemberships;
use TeacherOS\Modules\Classes\Classes;
use TeacherOS\Modules\Classes\ClassInput;
use TeacherOS\Modules\Guardians\ContactDetails;
use TeacherOS\Modules\Guardians\Guardians;
use TeacherOS\Modules\Persons\PersonChoice;
use TeacherOS\Modules\Persons\PersonName;
use TeacherOS\Modules\SchoolSettings\SchoolSettings;
use TeacherOS\Modules\SchoolYears\SchoolYears;
use TeacherOS\Modules\SchoolYears\SchoolYearSpan;
use TeacherOS\Modules\Students\StudentInput;
use TeacherOS\Modules\Students\Students;
use TeacherOS\Modules\Subjects\SubjectInput;
use TeacherOS\Modules\Subjects\Subjects;
use TeacherOS\Modules\TeacherAssignments\TeacherAssignmentKind;
use TeacherOS\Modules\TeachingGroupMemberships\TeachingGroupMemberships;
use TeacherOS\Modules\TeachingGroups\TeachingGroupInput;
use TeacherOS\Modules\TeachingGroups\TeachingGroups;
use TeacherOS\Shared\Assignments\Assignments;
use TeacherOS\Shared\Audit\Actor;
use TeacherOS\Shared\Clock\FixedClock;
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Database\Transactions;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Modules\ModuleCatalog;
use TeacherOS\Shared\Modules\ModuleEntitlements;

/** CLI-Orchestrierung; fachliche Schreibzugriffe ausschliesslich ueber Domaenen-Services. */
final class TestDataGenerator
{
    // Auch archivierter Bestand verhindert einen Lauf. Setup-Rollen und Audit sind kein Fachbestand.
    private const DATA_TABLES = [
        'accounts', 'persons', 'students', 'school_years', 'classes', 'subjects', 'teaching_groups',
        'class_memberships', 'teaching_group_memberships', 'class_leaders', 'teacher_assignments', 'student_leaves',
        'school_settings', 'module_entitlements', 'student_guardians', 'person_phones', 'person_addresses', 'student_emergency_contacts',
        'inventory_areas', 'inventory_storage_locations', 'inventory_items', 'inventory_stocks', 'inventory_book_titles',
        'inventory_copies', 'inventory_loans', 'inventory_damages', 'inventory_stock_entries', 'inventory_item_events',
        'inventory_numbers', 'inventory_copy_batches',
    ];

    /** @return array<string,int> */
    public function generate(TestDataOptions $options): array
    {
        TestDataGuard::assertEnabled();
        $password = TestDataAccounts::password(); // Vor jeder DB-/Auth-Verbindung und jedem Schreibzugriff.
        $pdo = DB::getInstance();
        $lockName = 'teacheros.test_data.' . substr(hash('sha256', Config::getString('DB_NAME')), 0, 24);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new CodedException('test_data_busy', 409, 'Ein Testdaten-Generator laeuft bereits fuer diese Datenbank.');
        }
        try {
            foreach (self::DATA_TABLES as $table) {
                if ($pdo->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn() !== false) {
                    throw new CodedException($options->reset ? 'test_data_reset_unavailable' : 'test_data_exists', 409,
                        'Es sind bereits Daten vorhanden. Es wurde nichts veraendert. Eine zuvor geleerte, frisch migrierte eigene Entwicklungs-/Testdatenbank und eine passende frische Auth-Testinstanz verwenden; der Generator loescht keinen Bestand.');
                }
            }
            return $this->create(TestDataPlan::fromSeed($options->seed), $password);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }

    /** @return array<string,int> */
    private function create(TestDataPlan $plan, #[\SensitiveParameter] string $password): array
    {
        $actor = Actor::cli();
        $accounts = (new TestDataAccounts())->create($plan, $password);
        (new SchoolSettings())->update($actor, ['max_class_leaders_per_class' => 2, 'max_teachers_per_teaching_group' => 2]);
        foreach (ModuleCatalog::switchable() as $module) {
            (new ModuleEntitlements())->change($module, true, $actor);
        }
        $years = [];
        foreach (TestDataPlan::YEARS as $span) {
            $years[] = (new SchoolYears())->create($actor, SchoolYearSpan::fromStrings($span['starts_on'], $span['ends_on']));
        }
        $subjects = [];
        foreach (TestDataPlan::SUBJECTS as $code => $name) {
            $subjects[$code] = (new Subjects())->create($actor, SubjectInput::fromInput($code, $name));
        }
        $students = new Students();
        $studentIds = [];
        foreach ($plan->students as $student) {
            $studentIds[] = $students->create($actor, StudentInput::fromInput(
                $student['first_name'], $student['last_name'], $student['birth_date'], new SystemClock(),
            ))->id;
        }
        $counts = ['school_years' => 2, 'classes' => 24, 'students' => count($studentIds), 'teachers' => 40,
            'school_leaders' => 2, 'secretariat' => 2, 'school_admins' => 1, 'guardians' => count($plan->guardians),
            'teaching_groups' => 0, 'class_leaders' => 0, 'leavers' => 0];
        $memberships = new ClassMemberships();
        $classLeaders = new Assignments(ClassLeaderKind::get());
        $teacherAssignments = new Assignments(TeacherAssignmentKind::get());
        $classIds = [];
        foreach ($plan->classes as $index => $classPlan) {
            $year = $years[$classPlan['year']];
            $span = TestDataPlan::YEARS[$classPlan['year']];
            $classIds[$index] = (new Classes())->create($actor, ClassInput::fromInput($year->id, $classPlan['grade'], $classPlan['name']))->id;
            foreach ($classPlan['leaders'] as $teacher) {
                $classLeaders->create($actor, $classIds[$index], $accounts['teachers'][$teacher], $span['starts_on'], $span['ends_on']);
                $counts['class_leaders']++;
            }
            foreach ($classPlan['students'] as $student) {
                $memberships->create($actor, $classIds[$index], $studentIds[$student], $span['starts_on'], $span['ends_on']);
            }
        }
        $groups = new TeachingGroups();
        $groupMemberships = new TeachingGroupMemberships();
        $assignment = 0;
        foreach ($plan->classes as $index => $classPlan) {
            $span = TestDataPlan::YEARS[$classPlan['year']];
            foreach (TestDataPlan::subjectsForGrade($classPlan['grade']) as $code) {
                $elective = in_array($code, ['F', 'AES', 'T'], true);
                // Wahlpflicht gemeinsam fuer a und b einer Stufe, in beiden Schuljahren derselbe Wahlgang je Person.
                if ($elective && $index % 2 === 1) {
                    continue;
                }
                $indices = $elective ? [$index, $index + 1] : [$index];
                $name = $code . ' ' . ($elective ? $classPlan['grade'] . 'a/b Fiktiv' : $classPlan['name']);
                $group = $groups->create($actor, TeachingGroupInput::fromInput($years[$classPlan['year']]->id, $subjects[$code]->id,
                    $name, array_map(static fn (int $i): string => $classIds[$i], $indices)));
                $teacherAssignments->create($actor, $group->id, $accounts['teachers'][$assignment++ % 40], $span['starts_on'], $span['ends_on']);
                // Die normalen Dienste unterstuetzen verschachtelte Transaktionen (wie beim CSV-Import).
                // Ein Commit pro Fachgruppe vermeidet tausende einzelne Platten-Synchronisationen.
                Transactions::run(function () use ($indices, $plan, $elective, $code, $groupMemberships, $actor, $group, $studentIds, $span): void {
                    foreach ($indices as $classIndex) {
                        foreach ($plan->classes[$classIndex]['students'] as $student) {
                            if (($elective && $plan->students[$student]['elective'] !== $code)
                                || ($code === 'REL' && $student % 2 !== 0) || ($code === 'ETH' && $student % 2 === 0)) {
                                continue;
                            }
                            $groupMemberships->create($actor, $group->id, $studentIds[$student], $span['starts_on'], $span['ends_on']);
                        }
                    }
                });
                $counts['teaching_groups']++;
            }
        }
        $guardians = new Guardians();
        foreach ($plan->guardians as $guardian) {
            $startsOn = TestDataPlan::YEARS[$plan->students[$guardian['student']]['entry_year']]['starts_on'];
            $link = $guardians->add($actor, $studentIds[$guardian['student']],
                PersonChoice::create(PersonName::fromInput($guardian['first_name'], $guardian['last_name']), allowDuplicate: true),
                $guardian['relationship'], true, true, $startsOn, null);
            $guardians->setContactDetails($actor, $link->guardianId, ContactDetails::fromInput(
                [['label' => 'mobile', 'number' => $guardian['phone']]],
                ['street' => $guardian['street'], 'postal_code' => TestDataPlan::POSTAL_CODE, 'city' => TestDataPlan::CITY]));
        }
        // Synthetische Historie am damaligen Stichtag durch denselben fachlichen Austrittsdienst wiedergeben.
        $historicalStudents = new Students(clock: new FixedClock(TestDataPlan::YEARS[0]['ends_on']));
        $currentStudents = [];
        foreach ($plan->students as $index => $student) {
            if ($student['leaves']) {
                $historicalStudents->leave($actor, $studentIds[$index], TestDataPlan::YEARS[0]['ends_on']);
                $counts['leavers']++;
            } else {
                $currentStudents[] = $studentIds[$index];
            }
        }
        return array_merge($counts, (new TestDataInventory())->create($accounts['teachers'], $currentStudents));
    }
}

<?php

declare(strict_types=1);

namespace TeacherOS\Development;

use Hoelzle\Core\Config\Config;
use Hoelzle\Core\Database\DB;
use TeacherOS\Modules\Accounts\AccountInvitations;
use TeacherOS\Modules\ClassLeaders\ClassLeaderKind;
use TeacherOS\Modules\ClassMemberships\ClassMemberships;
use TeacherOS\Modules\Classes\Classes;
use TeacherOS\Modules\Classes\ClassInput;
use TeacherOS\Modules\Persons\PersonChoice;
use TeacherOS\Modules\Persons\PersonName;
use TeacherOS\Modules\Guardians\ContactDetails;
use TeacherOS\Modules\Guardians\Guardians;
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
use TeacherOS\Shared\Clock\SystemClock;
use TeacherOS\Shared\Exceptions\CodedException;
use TeacherOS\Shared\Security\AccessAdministration;
use TeacherOS\Shared\Security\RoleOverview;

/** CLI-Orchestrierung; alle fachlichen Schreibzugriffe laufen durch die normalen Domaenen-Services. */
final class TestDataGenerator
{
    // Nur lesend, auch archivierte und ausgetretene Datensaetze zaehlen. Setup-Rollen und Audit sind kein Fachbestand.
    private const DATA_TABLES = [
        'accounts', 'persons', 'students', 'school_years', 'classes', 'subjects', 'teaching_groups',
        'class_memberships', 'teaching_group_memberships', 'class_leaders', 'teacher_assignments', 'student_leaves',
        'school_settings', 'module_entitlements', 'student_guardians', 'person_phones', 'person_addresses', 'student_emergency_contacts',
    ];

    /** @return array{classes:int,students:int,teachers:int,teaching_groups:int,guardians:int} */
    public function generate(TestDataOptions $options): array
    {
        TestDataGuard::assertEnabled();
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
                    throw $options->reset
                        ? new CodedException('test_data_reset_unavailable', 409, 'Ein vollstaendiger Reset ist ueber die vorhandenen Domaenen-Services nicht moeglich (Historie und Konten). Es wurde nichts veraendert. Verwenden Sie eine neue, migrierte Entwicklungs-/Testdatenbank.')
                        : new CodedException('test_data_exists', 409, 'Es sind bereits Daten vorhanden. Es wurde nichts veraendert; --reset kann den Bestand auf diesem Stand ebenfalls nicht zuruecksetzen.');
                }
            }
            $roles = array_column((new RoleOverview())->list(), null, 'key');
            $teacherRole = ($roles['lehrkraft'] ?? null)?->id
                ?? throw new CodedException('test_data_role_missing', 409, 'Die Standardrolle Lehrkraft fehlt. Bitte zuerst die Migrationen ausfuehren.');
            return $this->create(TestDataPlan::fromSeed($options->seed), $teacherRole);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }

    /** @return array{classes:int,students:int,teachers:int,teaching_groups:int,guardians:int} */
    private function create(TestDataPlan $plan, string $teacherRole): array
    {
        $actor = Actor::cli();
        $invitations = new AccountInvitations();
        $access = new AccessAdministration();
        $teacherIds = [];
        foreach ($plan->teachers as $number => $loginName) {
            // Ohne E-Mail: der normale Einladungsweg liefert einen Code und versendet keine Mail (ADR 0002 G6). Jedes Konto gehoert zu
            // einer Person (Ticket #99), die mit der Einladung entsteht.
            $name = $plan->teacherNames[$number];
            $person = PersonChoice::create(PersonName::fromInput($name['first_name'], $name['last_name']), allowDuplicate: true);
            $invitation = $invitations->invite(null, $loginName, $actor, $person);
            $access->assignRole($actor, $invitation->publicUserId, $teacherRole);
            $teacherIds[] = $invitation->publicUserId;
        }

        $year = (new SchoolYears())->create($actor, SchoolYearSpan::fromStrings(TestDataPlan::STARTS_ON, TestDataPlan::ENDS_ON));
        $subjects = [];
        foreach (TestDataPlan::SUBJECTS as $code => $name) {
            $subjects[] = (new Subjects())->create($actor, SubjectInput::fromInput($code, $name));
        }
        $students = new Students();
        $memberships = new ClassMemberships();
        $groupMemberships = new TeachingGroupMemberships();
        $classLeaders = new Assignments(ClassLeaderKind::get());
        $teacherAssignments = new Assignments(TeacherAssignmentKind::get());
        $studentIds = [];
        $counts = ['classes' => 0, 'students' => 0, 'teachers' => count($teacherIds), 'teaching_groups' => 0, 'guardians' => 0];
        foreach ($plan->classes as $classNumber => $classPlan) {
            $class = (new Classes())->create($actor, ClassInput::fromInput($year->id, 7, $classPlan['name']));
            $classLeaders->create($actor, $class->id, $teacherIds[$classNumber], null, null);
            $counts['classes']++;
            foreach ($classPlan['students'] as $studentPlan) {
                $student = $students->create($actor, StudentInput::fromInput(
                    $studentPlan['first_name'], $studentPlan['last_name'], $studentPlan['birth_date'], new SystemClock(),
                ));
                $memberships->create($actor, $class->id, $student->id, null, null);
                $studentIds[] = $student->id;
                $counts['students']++;
            }
            foreach ($subjects as $number => $subject) {
                $group = (new TeachingGroups())->create($actor, TeachingGroupInput::fromInput(
                    $year->id, $subject->id, $subject->code . ' ' . $class->name, [$class->id],
                ));
                $teacherAssignments->create($actor, $group->id, $teacherIds[$number], null, null);
                $addition = $groupMemberships->addClass($actor, $group->id, $class->id, TestDataPlan::STARTS_ON);
                if ($addition->skipped !== [] || count($addition->added) !== count($classPlan['students'])) {
                    throw new CodedException('test_data_membership_incomplete', 409, 'Die Fachgruppe konnte nicht alle erzeugten Klassenmitglieder uebernehmen. Bereits erzeugte Daten bleiben erhalten.');
                }
                $counts['teaching_groups']++;
            }
        }
        // Erziehungsberechtigte (Ticket #100): ueber den normalen Weg dem Kind zugeordnet, Einsicht und Kontakt an, ab Schuljahresbeginn,
        // mit erkennbar fiktiven Kontaktdaten.
        $guardians = new Guardians();
        foreach ($plan->guardians as $guardian) {
            $link = $guardians->add(
                $actor,
                $studentIds[$guardian['student']],
                PersonChoice::create(PersonName::fromInput($guardian['first_name'], $guardian['last_name']), allowDuplicate: true),
                $guardian['relationship'],
                true,
                true,
                TestDataPlan::STARTS_ON,
                null,
            );
            $guardians->setContactDetails($actor, $link->guardianId, ContactDetails::fromInput(
                [['label' => 'mobile', 'number' => $guardian['phone']]],
                ['street' => $guardian['street'], 'postal_code' => TestDataPlan::POSTAL_CODE, 'city' => TestDataPlan::CITY],
            ));
            $counts['guardians']++;
        }
        return $counts;
    }
}

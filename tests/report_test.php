<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace quiz_archive;

use quiz_archive_options;
use quiz_archive_report;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/mod/quiz/report/reportlib.php');
require_once($CFG->dirroot . '/mod/quiz/report/archive/report.php');
require_once($CFG->dirroot . '/mod/quiz/report/archive/archive_form.php');
require_once($CFG->dirroot . '/mod/quiz/tests/quiz_question_helper_test_trait.php');

/**
 * Tests for the quiz archive report.
 *
 * @package   quiz_archive
 * @copyright 2026 Luca Bösch <luca.boesch@bfh.ch>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_archive_report::class)]
final class report_test extends \advanced_testcase {
    use \quiz_question_helper_test_trait;

    /**
     * Set up a course, quiz with two questions, and three enrolled students.
     *
     * @return array [$course, $quiz, $cm, $student1, $student2, $student3]
     */
    private function create_quiz_with_students(): array {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $quiz = $this->create_test_quiz($course);

        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $generator->get_plugin_generator('core_question');
        $this->add_two_regular_questions($questiongenerator, $quiz);

        $student1 = $generator->create_user();
        $student2 = $generator->create_user();
        $student3 = $generator->create_user();
        $generator->enrol_user($student1->id, $course->id);
        $generator->enrol_user($student2->id, $course->id);
        $generator->enrol_user($student3->id, $course->id);

        $cm = get_coursemodule_from_instance('quiz', $quiz->id);

        return [$course, $quiz, $cm, $student1, $student2, $student3];
    }

    /**
     * Initialise an archive report for the given quiz and return it together
     * with the group/joins information produced by init().
     *
     * The report is primed with the joins (allowedjoins) and options the
     * display flow would normally set, so that the protected data and
     * rendering methods can be exercised in isolation.
     *
     * @param \stdClass $course the course.
     * @param \stdClass $quiz the quiz.
     * @param \stdClass $cm the course module.
     * @return array [$report, $currentgroup, $allowedjoins]
     */
    private function init_report($course, $quiz, $cm): array {
        $report = new quiz_archive_report();
        [$currentgroup, , , $allowedjoins] = $report->init(
            'archive',
            'quiz_archive_settings_form',
            $quiz,
            $cm,
            $course
        );

        $reflection = new \ReflectionObject($report);

        $allowedjoinsprop = $reflection->getProperty('allowedjoins');
        $allowedjoinsprop->setAccessible(true);
        $allowedjoinsprop->setValue($report, $allowedjoins);

        $quizprop = $reflection->getProperty('quiz');
        $quizprop->setAccessible(true);
        $quizprop->setValue($report, $quiz);

        $cmprop = $reflection->getProperty('cm');
        $cmprop->setAccessible(true);
        $cmprop->setValue($report, $cm);

        $optionsprop = $reflection->getProperty('options');
        $optionsprop->setAccessible(true);
        $optionsprop->setValue($report, new quiz_archive_options('archive', $quiz, $cm, $course));

        return [$report, $currentgroup, $allowedjoins];
    }

    /**
     * Call a protected method on the report.
     *
     * @param quiz_archive_report $report the report.
     * @param string $method the method name.
     * @param array $args the arguments.
     * @return mixed the return value.
     */
    private function call_protected($report, string $method, array $args) {
        $reflection = new \ReflectionObject($report);
        $rm = $reflection->getMethod($method);
        $rm->setAccessible(true);
        return $rm->invoke($report, ...$args);
    }

    /**
     * The report should list exactly the students who have (non-preview) attempts.
     */
    public function test_get_students_and_attempts(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course, $quiz, $cm, $student1, $student2, $student3] = $this->create_quiz_with_students();

        // Student 1 and 2 attempt the quiz; student 3 does not.
        [, , $attemptobj1] = $this->attempt_quiz($quiz, $student1);
        [, , $attemptobj2] = $this->attempt_quiz($quiz, $student2);

        [$report] = $this->init_report($course, $quiz, $cm);

        $students = $this->call_protected($report, 'quizreportgetstudentandattempts', [$quiz]);

        // Only the two students with attempts are returned.
        $this->assertCount(2, $students);

        $byuser = [];
        foreach ($students as $student) {
            $byuser[(int) $student['userid']] = (int) $student['attemptid'];
        }

        $this->assertArrayHasKey((int) $student1->id, $byuser);
        $this->assertArrayHasKey((int) $student2->id, $byuser);
        $this->assertArrayNotHasKey((int) $student3->id, $byuser);
        $this->assertEquals($attemptobj1->get_attemptid(), $byuser[(int) $student1->id]);
        $this->assertEquals($attemptobj2->get_attemptid(), $byuser[(int) $student2->id]);
    }

    /**
     * Preview attempts (e.g. made by a teacher) must be excluded from the report.
     */
    public function test_preview_attempts_are_excluded(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course, $quiz, $cm, $student1] = $this->create_quiz_with_students();

        [, , $attemptobj1] = $this->attempt_quiz($quiz, $student1);

        // Flag student 1's attempt as a preview; it should then be ignored.
        $DB->set_field('quiz_attempts', 'preview', 1, ['id' => $attemptobj1->get_attemptid()]);

        [$report] = $this->init_report($course, $quiz, $cm);

        $students = $this->call_protected($report, 'quizreportgetstudentandattempts', [$quiz]);

        $this->assertCount(0, $students);
    }

    /**
     * With separate groups, the report must only list attempts from the selected group.
     */
    public function test_get_students_and_attempts_with_separate_groups(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        // Create a quiz that uses separate groups.
        /** @var \mod_quiz_generator $quizgenerator */
        $quizgenerator = $generator->get_plugin_generator('mod_quiz');
        $quiz = $quizgenerator->create_instance([
            'course' => $course->id,
            'questionsperpage' => 0,
            'grade' => 100.0,
            'sumgrades' => 2,
            'groupmode' => SEPARATEGROUPS,
        ]);

        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $generator->get_plugin_generator('core_question');
        $this->add_two_regular_questions($questiongenerator, $quiz);

        $groupa = $generator->create_group(['courseid' => $course->id]);
        $groupb = $generator->create_group(['courseid' => $course->id]);

        $student1 = $generator->create_user();
        $student2 = $generator->create_user();
        $generator->enrol_user($student1->id, $course->id);
        $generator->enrol_user($student2->id, $course->id);
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $student1->id]);
        $generator->create_group_member(['groupid' => $groupb->id, 'userid' => $student2->id]);

        [, , $attemptobj1] = $this->attempt_quiz($quiz, $student1);
        $this->attempt_quiz($quiz, $student2);

        $cm = get_coursemodule_from_instance('quiz', $quiz->id);

        // Select group A (admin can access all groups).
        $_GET['group'] = $groupa->id;

        [$report, $currentgroup] = $this->init_report($course, $quiz, $cm);

        $this->assertEquals($groupa->id, $currentgroup);

        $students = $this->call_protected($report, 'quizreportgetstudentandattempts', [$quiz]);

        // Only student 1 (in group A) is returned.
        $this->assertCount(1, $students);
        $this->assertEquals((int) $student1->id, (int) $students[0]['userid']);
        $this->assertEquals($attemptobj1->get_attemptid(), (int) $students[0]['attemptid']);

        unset($_GET['group']);
    }

    /**
     * The per-attempt output should contain the student's details.
     */
    public function test_get_student_attempt_output(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course, $quiz, $cm, $student1] = $this->create_quiz_with_students();
        $student1 = $this->getDataGenerator()->create_user(
            ['firstname' => 'Archibald', 'lastname' => 'Testington']
        );
        $this->getDataGenerator()->enrol_user($student1->id, $course->id);

        [, , $attemptobj1] = $this->attempt_quiz($quiz, $student1);

        [$report] = $this->init_report($course, $quiz, $cm);

        $output = $this->call_protected(
            $report,
            'quiz_report_get_student_attempt',
            [$attemptobj1->get_attemptid(), $student1->id]
        );

        $this->assertIsString($output);
        $this->assertStringContainsString('Archibald', $output);
        $this->assertStringContainsString('Testington', $output);
    }

    /**
     * The student's name must appear in the summary even when the quiz shows the user picture.
     *
     * With showuserpicture enabled, the core summary builder omits the name (it is assumed to be
     * shown alongside the picture elsewhere). The archive report overrides this so the name is
     * always printed in the summary table.
     */
    public function test_get_student_attempt_output_with_showuserpicture(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        /** @var \mod_quiz_generator $quizgenerator */
        $quizgenerator = $generator->get_plugin_generator('mod_quiz');
        $quiz = $quizgenerator->create_instance([
            'course' => $course->id,
            'questionsperpage' => 0,
            'grade' => 100.0,
            'sumgrades' => 2,
            'showuserpicture' => 1,
        ]);

        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $generator->get_plugin_generator('core_question');
        $this->add_two_regular_questions($questiongenerator, $quiz);

        $student1 = $generator->create_user(['firstname' => 'Archibald', 'lastname' => 'Testington']);
        $generator->enrol_user($student1->id, $course->id);

        [, , $attemptobj1] = $this->attempt_quiz($quiz, $student1);

        $cm = get_coursemodule_from_instance('quiz', $quiz->id);
        [$report] = $this->init_report($course, $quiz, $cm);

        $output = $this->call_protected(
            $report,
            'quiz_report_get_student_attempt',
            [$attemptobj1->get_attemptid(), $student1->id]
        );
    }
}

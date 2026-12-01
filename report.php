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

/**
 * This file defines the quiz archive report class.
 *
 * @package   quiz_archive
 * @copyright 2018 Luca Bösch <luca.boesch@bfh.ch>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_quiz\local\reports\report_base;
use mod_quiz\output\attempt_summary_information;
use mod_quiz\quiz_attempt;
use mod_quiz\question\display_options;
use mod_quiz\local\reports\attempts_report;

defined('MOODLE_INTERNAL') || die();

// This work-around is required until Moodle 4.2 is the lowest version we support.
if (class_exists('\mod_quiz\local\reports\report_base')) {
    class_alias('\mod_quiz\local\reports\attempts_report', '\quiz_archive_report_parent_class_alias');
    class_alias('\mod_quiz\quiz_attempt', '\quiz_archive_quiz_attempt');
    class_alias('\mod_quiz\question\display_options', '\quiz_archive_mod_quiz_display_options');
} else {
    // On pre-4.2 sites quiz_attempts_report extends quiz_default_report, so that base class must be
    // loaded first. The quiz report dispatcher normally does this, but when report.php is included
    // directly (e.g. from unit tests) we have to require it ourselves.
    require_once($CFG->dirroot . '/mod/quiz/report/default.php');
    require_once($CFG->dirroot . '/mod/quiz/report/attemptsreport.php');
    require_once($CFG->dirroot . '/mod/quiz/attemptlib.php');
    class_alias('\quiz_attempts_report', '\quiz_archive_report_parent_class_alias');
    class_alias('\quiz_attempt', '\quiz_archive_quiz_attempt');
    class_alias('\mod_quiz_display_options', '\quiz_archive_mod_quiz_display_options');
}

require_once($CFG->dirroot . '/mod/quiz/report/archive/archive_options.php');
require_once($CFG->dirroot . '/mod/quiz/report/archive/archive_form.php');
require_once($CFG->dirroot . '/mod/quiz/report/reportlib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->libdir . '/pagelib.php');
require_once($CFG->libdir . '/environmentlib.php');

/**
 * Quiz report subclass for the archive report.
 *
 * This report lists some combination of
 *  * what question each student saw (this makes sense if random questions were used).
 *  * the response they gave.
 *
 * @package   quiz_archive
 * @copyright 2018 Luca Bösch <luca.boesch@bfh.ch>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quiz_archive_report extends quiz_archive_report_parent_class_alias {
    /** @var object the questions that comprise this quiz.. */
    protected $questions;
    /** @var object course module object. */
    protected $cm;
    /** @var object course object. */
    protected $course;
    /** @var object display options for the report. */
    protected $options;
    /** @var \core\dml\sql_join joins, wheres and params for the students to show in the report. */
    protected $allowedjoins;
    /** @var object the quiz record for this report. */
    protected $quiz;

    /**
     * Display the report.
     *
     * @param object $quiz this quiz.
     * @param object $cm the course-module for this quiz.
     * @param object $course the course we are in.
     * @return bool
     * @throws moodle_exception
     */
    public function display($quiz, $cm, $course) {
        global $OUTPUT;

        [$currentgroup, $studentsjoins, $groupstudentsjoins, $allowedjoins] = $this->init(
            'archive',
            'quiz_archive_settings_form',
            $quiz,
            $cm,
            $course
        );

        $this->allowedjoins = $allowedjoins;

        $this->options = new quiz_archive_options('archive', $quiz, $cm, $course);

        if ($fromform = $this->form->get_data()) {
            $this->options->process_settings_from_form($fromform);
        } else {
            $this->options->process_settings_from_params();
        }

        $this->form->set_data($this->options->get_initial_form_data());

        $this->quiz = $quiz;
        $this->cm = $cm;
        $this->course = $course;

        // Check permissions.
        $this->context = context_module::instance($cm->id);
        require_capability('mod/quiz:grade', $this->context);

        // Get the list of questions in this quiz.
        $this->questions = quiz_report_get_significant_questions($quiz);

        $hasquestions = quiz_has_questions($quiz->id);

        // Start output.
        $this->print_header_and_tabs($cm, $course, $quiz, 'archive');

        $this->form->display();

        // What sort of page to display?
        if (!$hasquestions) {
            echo $OUTPUT->notification(get_string('nothingfound', 'quiz_grading'));
        } else {
            // If the quiz has a group mode, let viewers pick among the groups they are allowed to see.
            if (groups_get_activity_groupmode($cm)) {
                groups_print_activity_menu($cm, $this->get_base_url());
            }
            if ($currentgroup == self::NO_GROUPS_ALLOWED) {
                echo $OUTPUT->notification(get_string('notingroup'));
                return true;
            }
            $this->display_archive();
        }
        return true;
    }

    /**
     * Display all attempts.
     */
    protected function display_archive() {
        global $OUTPUT;
        $studentattempts = $this->quizreportgetstudentandattempts($this->quiz);
        if (count($studentattempts) === 0) {
            echo $OUTPUT->notification(get_string('nothingfound', 'quiz_grading'));
        }
        foreach ($studentattempts as $studentattempt) {
            echo $this->quiz_report_get_student_attempt($studentattempt['attemptid'], $studentattempt['userid']);
        }
    }

    /**
     * Get the ids of students in this quiz, in order.
     * @param object $quiz the quiz.
     * @return array of stdClass objects with fields
     *         ->userid, ->attemptid.
     */
    protected function quizreportgetstudentandattempts($quiz) {
        global $DB;

        // Construct the SQL.
        $joins = $this->allowedjoins;
        $sql = "SELECT quiza.id AS attemptid, u.id AS userid, u.firstname, u.lastname
                  FROM {user} u
                  JOIN {quiz_attempts} quiza ON quiza.userid = u.id
                  {$joins->joins}
                 WHERE quiza.quiz = :quizid AND quiza.preview = 0
                   AND {$joins->wheres}
              ORDER BY u.lastname, u.firstname";
        $params = array_merge(['quizid' => $quiz->id], $joins->params);
        $results = $DB->get_records_sql($sql, $params);
        $students = [];
        foreach ($results as $result) {
            array_push($students, ['userid' => $result->userid, 'attemptid' => $result->attemptid]);
        }
        return $students;
    }

    /**
     * Get the attempts of a students in this quiz.
     * @param int $attemptid the attempt id.
     * @param int $userid the user id.
     */
    protected function quiz_report_get_student_attempt($attemptid, $userid) {
        global $PAGE;
        $attemptobj = quiz_create_attempt_handling_errors($attemptid, $this->cm->id);

        // Summary table start.
        // ============================================================================.

        $slots = $attemptobj->get_slots();

        $renderer = $PAGE->get_renderer('mod_quiz');
        $string = '';

        if (method_exists($renderer, 'review_attempt_summary')) {
            // Force showuserpicture off so the student's name is listed in the summary table itself.
            // Otherwise create_for_attempt() omits it (it would only appear in the user picture block).
            $attemptobj->get_quiz()->showuserpicture = 0;
            $displayoptions = $attemptobj->get_display_options(true);
            $summarydata = attempt_summary_information::create_for_attempt(
                $attemptobj,
                $displayoptions
            );
            $string .= $renderer->review_attempt_summary($summarydata, 0);
        } else {
            // Pre-4.4 sites use the legacy summary table, which needs the summary data array built by hand.
            $summarydata = $this->quiz_report_get_legacy_summary_data($attemptobj);
            $string .= $renderer->review_summary_table($summarydata, 0);
        }

        // Summary table end.
        // ==============================================================================.

        // Display the questions. The overall goal is to have question_display_options from question/engine/lib.php
        // set so they would show what we wand and not show what we don't want.

        // Here we would call questions function on the renderer from mod/quiz/renderer.php but instead we do this
        // manually.
        $quba = question_engine::load_questions_usage_by_activity($attemptobj->get_uniqueid());
        if (method_exists($quba, 'preload_all_step_users')) {
            $quba->preload_all_step_users();
        }
        foreach ($slots as $slot) {
            // Here we would call render_question_helper function on the quiz_attempt from mod/quiz/renderer.php but
            // instead we do this manually.

            $originalslot = $attemptobj->get_original_slot($slot);
            $number = $attemptobj->get_question_number($originalslot);
            $displayoptions = $attemptobj->get_display_options_with_edit_link(true, $slot, "");
            $displayoptions->marks = 2;
            $displayoptions->manualcomment = 1;
            $displayoptions->feedback = 1;
            $displayoptions->history = $this->options->showhistory;
            $displayoptions->rightanswer = $this->options->showright;
            $displayoptions->correctness = 1;
            $displayoptions->numpartscorrect = 1;
            $displayoptions->flags = 1;
            $displayoptions->manualcommentlink = 0;

            // For random questions and variants the slot's question attempt can carry a different
            // max mark than the one the quiz assigned to the original slot. Override it on the usage
            // we actually render, then restore it so the change does not leak to later slots.
            if ($slot != $originalslot) {
                $originalmaxmark = $quba->get_question_attempt($slot)->get_max_mark();
                $quba->get_question_attempt($slot)->set_max_mark(
                    $quba->get_question_attempt($originalslot)->get_max_mark()
                );
            }
            $string .= $quba->render_question($slot, $displayoptions, $number);
            if ($slot != $originalslot) {
                $quba->get_question_attempt($slot)->set_max_mark($originalmaxmark);
            }
        }

        return $string;
    }

    /**
     * Build the legacy attempt summary data array for the summary table.
     *
     * This is only needed on pre-4.4 Moodle sites, which render the summary with
     * {@see quiz_renderer::review_summary_table()}. On Moodle 4.4 and later this
     * information is produced by {@see attempt_summary_information::create_for_attempt()}
     * instead, so building this array for those sites would be wasted work.
     *
     * @param quiz_archive_quiz_attempt $attemptobj the attempt object.
     * @return array the summary data, keyed as expected by review_summary_table().
     */
    protected function quiz_report_get_legacy_summary_data($attemptobj) {
        global $DB, $CFG;

        // Work out some time-related things.
        $attempt = $attemptobj->get_attempt();
        $quiz = $attemptobj->get_quiz();
        /* If showuserpicture were other than 0, the student's name would show only in the block. */
        $quiz->showuserpicture = 0;
        $options = quiz_archive_mod_quiz_display_options::make_from_quiz($this->quiz, quiz_attempt_state($quiz, $attempt));
        $options->flags = quiz_get_flag_option($attempt, context_module::instance($this->cm->id));
        $overtime = 0;

        if ($attempt->state == quiz_archive_quiz_attempt::FINISHED) {
            if ($timetaken = ($attempt->timefinish - $attempt->timestart)) {
                if ($quiz->timelimit && $timetaken > ($quiz->timelimit + 60)) {
                    $overtime = $timetaken - $quiz->timelimit;
                    $overtime = format_time($overtime);
                }
                $timetaken = format_time($timetaken);
            } else {
                $timetaken = "-";
            }
        } else {
            $timetaken = get_string('unfinished', 'quiz');
        }

        // Prepare summary information about the whole attempt.
        $summarydata = [];
        // We want the user information no matter what.
        $student = $DB->get_record('user', ['id' => $attemptobj->get_userid()]);
        $userpicture = new user_picture($student);
        $userpicture->courseid = $attemptobj->get_courseid();
        $summarydata['user'] = [
            'title'   => $userpicture,
            'content' => new action_link(
                new moodle_url('/user/view.php', [
                'id' => $student->id, 'course' => $attemptobj->get_courseid(), ]),
                fullname($student, true)
            ),
        ];

        // Timing information.
        $summarydata['startedon'] = [
            'title'   => get_string('startedon', 'quiz'),
            'content' => userdate($attempt->timestart),
        ];

        $summarydata['state'] = [
            'title'   => get_string('attemptstate', 'quiz'),
            'content' => quiz_archive_quiz_attempt::state_name($attempt->state),
        ];

        if ($attempt->state == quiz_archive_quiz_attempt::FINISHED) {
            $summarydata['completedon'] = [
                'title'   => get_string('completedon', 'quiz'),
                'content' => userdate($attempt->timefinish),
            ];
            $currentversion = normalize_version($CFG->release);
            if (version_compare($currentversion, '4.4', "<")) {
                // Beginning Moodle 4.4, the string 'timetaken' is deprecated and not used anymore.
                $summarydata['timetaken'] = [
                    'title' => get_string('timetaken', 'quiz'),
                    'content' => $timetaken,
                ];
            }
        }

        if (!empty($overtime)) {
            $summarydata['overdue'] = [
                'title'   => get_string('overdue', 'quiz'),
                'content' => $overtime,
            ];
        }

        // Show marks (if the user is allowed to see marks at the moment).
        $grade = quiz_rescale_grade($attempt->sumgrades, $quiz, false);
        if (
            $options->marks >= quiz_archive_mod_quiz_display_options::MARK_AND_MAX && quiz_has_grades($quiz)
                && $attempt->state == quiz_archive_quiz_attempt::FINISHED
        ) {
            // The grade can only be displayed for a finished attempt.
            if (is_null($grade)) {
                if (get_string_manager()->string_exists('gradenoun', 'moodle')) {
                    $gradenounstring = get_string('gradenoun');
                } else {
                    $gradenounstring = get_string('grade', 'quiz');
                }
                $summarydata['grade'] = [
                    'title'   => $gradenounstring,
                    'content' => quiz_format_grade($quiz, $grade),
                ];
            } else {
                // Show raw marks only if they are different from the grade (like on the view page).
                if ($quiz->grade != $quiz->sumgrades) {
                    $a = new stdClass();
                    $a->grade = quiz_format_grade($quiz, $attempt->sumgrades);
                    $a->maxgrade = quiz_format_grade($quiz, $quiz->sumgrades);
                    $summarydata['marks'] = [
                        'title'   => get_string('marks', 'quiz'),
                        'content' => get_string('outofshort', 'quiz', $a),
                    ];
                }

                // Now the scaled grade.
                $a = new stdClass();
                $a->grade = html_writer::tag('b', quiz_format_grade($quiz, $grade));
                $a->maxgrade = quiz_format_grade($quiz, $quiz->grade);
                if ($quiz->grade != 100) {
                    $a->percent = html_writer::tag(
                        'b',
                        format_float($attempt->sumgrades * 100 / $quiz->sumgrades, 0)
                    );
                    $formattedgrade = get_string('outofpercent', 'quiz', $a);
                } else {
                    $formattedgrade = get_string('outof', 'quiz', $a);
                }
                if (get_string_manager()->string_exists('gradenoun', 'moodle')) {
                    $gradenounstring = get_string('gradenoun');
                } else {
                    $gradenounstring = get_string('grade', 'quiz');
                }
                $summarydata['grade'] = [
                    'title'   => $gradenounstring,
                    'content' => $formattedgrade,
                ];
            }
        }

        // Any additional summary data from the behaviour.
        $summarydata = array_merge($summarydata, $attemptobj->get_additional_summary_data($options));

        // Feedback if there is any, and the user is allowed to see it now.
        $feedback = $attemptobj->get_overall_feedback($grade);
        if ($options->overallfeedback && $feedback) {
            $summarydata['feedback'] = [
                'title' => get_string('feedback', 'quiz'),
                'content' => $feedback,
            ];
        }

        return $summarydata;
    }
}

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

namespace local_deadline_extension;

use core\hook\navigation\secondary_extend;
use core\hook\output\before_footer_html_generation;

defined('MOODLE_INTERNAL') || die();

/**
 * Hook callbacks for adding course/activity navigation tabs and quick-action buttons.
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {
    /** @var string[] Page layouts where action bars are never rendered. */
    private const EXCLUDED_LAYOUTS = ['maintenance', 'print', 'redirect', 'embedded', 'popup', 'frametop', 'login', 'secure'];

    /**
     * Add Deadline Extension tabs to course and assign/quiz secondary navigation.
     *
     * @param secondary_extend $hook
     */
    public static function secondary_extend(secondary_extend $hook): void {
        global $PAGE;

        if (during_initial_install() || !get_config('local_deadline_extension', 'version')) {
            return;
        }
        $course = $PAGE->course;
        if (!isloggedin() || isguestuser() || !$course || (int) $course->id === SITEID) {
            return;
        }

        $context = $PAGE->context;
        if (!in_array($context->contextlevel, [CONTEXT_COURSE, CONTEXT_MODULE], true)) {
            return;
        }

        $courseid = (int) $course->id;
        $coursecontext = \context_course::instance($courseid);
        $secondary = $hook->get_secondaryview();

        $cmid = 0;
        $cm = $PAGE->cm;
        if ($context->contextlevel === CONTEXT_MODULE && $cm) {
            if (in_array($cm->modname, extension_manager::SUPPORTED_MODULES, true)) {
                $cmid = (int) $cm->id;
            }
        }

        $canrequest = has_capability('local/deadline_extension:request', $coursecontext);
        $canviewown = has_capability('local/deadline_extension:viewown', $coursecontext);
        $canreview = has_capability('local/deadline_extension:review', $coursecontext);

        if ($canrequest) {
            $reqparams = ['courseid' => $courseid];
            if ($cmid > 0) {
                $reqparams['cmid'] = $cmid;
            }
            $requrl = new \moodle_url('/local/deadline_extension/request.php', $reqparams);
            $node = $secondary->add(
                get_string('nav_request', 'local_deadline_extension'),
                $requrl,
                \navigation_node::TYPE_CUSTOM,
                null,
                'local_de_request'
            );
            if ($PAGE->url->compare(new \moodle_url('/local/deadline_extension/request.php'), URL_MATCH_BASE)) {
                $node->make_active();
            }
        }

        if ($canviewown && !$canreview) {
            $myurl = new \moodle_url('/local/deadline_extension/myrequests.php', ['courseid' => $courseid]);
            $node = $secondary->add(
                get_string('nav_myrequests', 'local_deadline_extension'),
                $myurl,
                \navigation_node::TYPE_CUSTOM,
                null,
                'local_de_myrequests'
            );
            if ($PAGE->url->compare($myurl, URL_MATCH_BASE)) {
                $node->make_active();
            }
        }

        if ($canreview) {
            $pending = extension_manager::count_pending_requests($courseid);
            $label = $pending > 0
                ? get_string('nav_manage_count', 'local_deadline_extension', $pending)
                : get_string('nav_manage', 'local_deadline_extension');
            $manageurl = new \moodle_url('/local/deadline_extension/manage.php', ['courseid' => $courseid]);
            $node = $secondary->add(
                $label,
                $manageurl,
                \navigation_node::TYPE_CUSTOM,
                null,
                'local_de_manage'
            );
            $reviewurl = new \moodle_url('/local/deadline_extension/review.php');
            if ($PAGE->url->compare($manageurl, URL_MATCH_BASE) || $PAGE->url->compare($reviewurl, URL_MATCH_BASE)) {
                $node->make_active();
            }
        }
    }

    /**
     * Render a quick-access Deadline Extension bar on course and assign/quiz activity pages.
     *
     * @param before_footer_html_generation $hook
     */
    public static function before_footer_html_generation(before_footer_html_generation $hook): void {
        global $PAGE, $USER;

        if (during_initial_install() || !get_config('local_deadline_extension', 'version')) {
            return;
        }
        if (!isloggedin() || isguestuser() || in_array($PAGE->pagelayout, self::EXCLUDED_LAYOUTS, true)) {
            return;
        }

        if ($PAGE->pagetype === 'my-index') {
            self::render_dashboard_badges($hook, (int) $USER->id);
            return;
        }

        $course = $PAGE->course;
        if (!$course || (int) $course->id === SITEID) {
            return;
        }

        $iscourseview = strpos($PAGE->pagetype, 'course-view-') === 0;
        $isactivityview = in_array($PAGE->pagetype, ['mod-assign-view', 'mod-quiz-view'], true);
        if (!$iscourseview && !$isactivityview) {
            return;
        }

        $courseid = (int) $course->id;
        $coursecontext = \context_course::instance($courseid);
        $canrequest = has_capability('local/deadline_extension:request', $coursecontext);
        $canviewown = has_capability('local/deadline_extension:viewown', $coursecontext);
        $canreview = has_capability('local/deadline_extension:review', $coursecontext);

        if (!$canrequest && !$canviewown && !$canreview) {
            return;
        }

        $reqparams = ['courseid' => $courseid];
        $cm = $PAGE->cm;
        if ($isactivityview && $cm) {
            $reqparams['cmid'] = (int) $cm->id;
        }

        $pendingcount = $canreview ? extension_manager::count_pending_requests($courseid) : 0;

        $hook->add_html($hook->renderer->render_from_template('local_deadline_extension/course_action_bar', [
            'uniqid' => uniqid(),
            'canrequest' => $canrequest,
            'canviewown' => $canviewown && !$canreview,
            'canreview' => $canreview,
            'haspending' => $pendingcount > 0,
            'pendingcount' => $pendingcount,
            'pendinglabel' => get_string('actionbar_pending_badge', 'local_deadline_extension', $pendingcount),
            'requesturl' => (new \moodle_url('/local/deadline_extension/request.php', $reqparams))->out(false),
            'myrequestsurl' => (new \moodle_url('/local/deadline_extension/myrequests.php', ['courseid' => $courseid]))->out(false),
            'manageurl' => (new \moodle_url('/local/deadline_extension/manage.php', ['courseid' => $courseid]))->out(false),
        ]));
    }

    /**
     * Inject pending deadline extension badges under course categories on Dashboard and My Courses.
     *
     * @param before_footer_html_generation $hook
     * @param int $userid
     */
    private static function render_dashboard_badges(before_footer_html_generation $hook, int $userid): void {
        $pendingcourses = extension_manager::get_pending_counts_for_teacher($userid);
        if (empty($pendingcourses)) {
            return;
        }

        $items = [];
        $payload = [];
        foreach ($pendingcourses as $cid => $info) {
            $cnt = (int) $info['count'];
            $label = $cnt === 1
                ? get_string('dashboard_pending_single', 'local_deadline_extension')
                : get_string('dashboard_pending_plural', 'local_deadline_extension', $cnt);
            $url = (new \moodle_url('/local/deadline_extension/manage.php', [
                'courseid' => $cid,
                'status' => extension_manager::STATUS_PENDING,
            ]))->out(false);
            $items[] = [
                'courseid' => $cid,
                'shortname' => $info['shortname'],
                'fullname' => $info['fullname'],
                'count' => $cnt,
                'label' => $label,
                'url' => $url,
            ];
            $payload[(string) $cid] = [
                'label' => $label,
                'url' => $url,
            ];
        }

        $hook->add_html($hook->renderer->render_from_template('local_deadline_extension/dashboard_badges', [
            'uniqid' => uniqid(),
            'courses' => $items,
            'payloadjson' => json_encode($payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT),
        ]));
    }
}

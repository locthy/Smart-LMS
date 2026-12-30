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

namespace local_early_warning;

use core\hook\navigation\secondary_extend;

defined('MOODLE_INTERNAL') || die();

/**
 * Hook callbacks for integrating Early Warning into Moodle course navigation.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {
    /**
     * Add the Early Warning Dashboard tab to course and activity secondary navigation.
     *
     * @param secondary_extend $hook Secondary navigation extension hook.
     * @return void
     */
    public static function secondary_extend(secondary_extend $hook): void {
        global $PAGE;

        if (during_initial_install() || !get_config('local_early_warning', 'version')) {
            return;
        }

        $course = $PAGE->course;
        if (!isloggedin() || isguestuser() || !$course || (int)$course->id === SITEID) {
            return;
        }

        $context = $PAGE->context;
        if (!in_array($context->contextlevel, [CONTEXT_COURSE, CONTEXT_MODULE], true)) {
            return;
        }

        $courseid = (int)$course->id;
        $coursecontext = \context_course::instance($courseid);
        $canviewlecturer = has_capability('local/early_warning:view', $coursecontext);
        $canviewown = has_capability('local/early_warning:viewown', $coursecontext);
        if (!$canviewlecturer && !$canviewown) {
            return;
        }

        $secondary = $hook->get_secondaryview();

        // Avoid duplicate registration if the hook runs more than once on the same view.
        if ($secondary->get('local_early_warning_dashboard', \navigation_node::TYPE_CUSTOM)) {
            return;
        }

        // Move course "Settings" (editsettings) into the "More" dropdown for users who can see
        // Early Warning, matching the reference layout where Settings is not a top-level tab
        // while keeping it accessible inside "More".
        if ($canviewlecturer) {
            $settingsnode = $secondary->get('editsettings', \navigation_node::TYPE_SETTING);
            if ($settingsnode) {
                $settingsnode->set_force_into_more_menu(true);
            }
        }

        // Collect currently visible (non-forced) top-level tabs in display order.
        $visiblekeys = [];
        foreach ($secondary->children as $child) {
            if (!$child->forceintomoremenu && $child->showinsecondarynavigation && $child->display) {
                $visiblekeys[] = $child->key;
            }
        }

        // Moodle core caps directly displayed secondary nav tabs at MAX_DISPLAYED_NAV_NODES (5).
        // Insert Early Warning into the last directly visible slot (index 4, after Course,
        // Participants, Grades, Activities) when 5+ visible tabs exist; otherwise append so
        // it still stays directly visible.
        $maxvisible = \core\navigation\views\secondary::MAX_DISPLAYED_NAV_NODES;
        $beforekey = $visiblekeys[$maxvisible - 1] ?? null;

        $dashboardurl = new \moodle_url('/local/early_warning/index.php', ['courseid' => $courseid]);
        $node = \navigation_node::create(
            get_string('nav_dashboard', 'local_early_warning'),
            $dashboardurl,
            \navigation_node::TYPE_CUSTOM,
            null,
            'local_early_warning_dashboard'
        );
        $secondary->add_node($node, $beforekey);

        if ($PAGE->url->compare(new \moodle_url('/local/early_warning/index.php'), URL_MATCH_BASE)) {
            $node->make_active();
        }
    }
}

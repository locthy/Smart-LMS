<?php
defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Early Warning';
$string['early_warning:view'] = 'View student risk insights and predictions';
$string['early_warning:configure'] = 'Configure course early warning rules and thresholds';
$string['early_warning:manage'] = 'Trigger risk analysis and manage student risk interventions';
$string['task_evaluate_course_risks'] = 'Evaluate student academic risk across courses';
$string['serviceunavailable'] = 'Early Warning AI service is unreachable at {$a}.';
$string['invalidresponse'] = 'Early Warning AI service returned an invalid response (HTTP {$a}).';
$string['serviceerror'] = 'Early Warning AI service returned an error: {$a}.';
$string['nav_dashboard'] = 'Early Warning Dashboard';
$string['dashboard_title'] = 'Early Warning Dashboard';

// Risk level labels.
$string['risk_high'] = 'High';
$string['risk_med'] = 'Med';
$string['risk_low'] = 'Low';
$string['risk_unknown'] = 'Unknown';
$string['risk_high_badge'] = 'HIGH';
$string['risk_med_badge'] = 'MED';
$string['risk_low_badge'] = 'LOW';
$string['risk_unknown_badge'] = 'N/A';

// Top contributing factor labels for student diagnostics.
$string['factor_max_consecutive_days_without_access'] = 'Longest inactivity streak: {$a} consecutive day(s)';
$string['factor_days_with_logs_avg'] = 'Average engagement: {$a} active day(s)/week';
$string['factor_first_log_days_diff'] = 'First course access: {$a} day(s) after start';
$string['factor_missed_assigns'] = 'Missed assignments: {$a}';
$string['factor_delay_avg'] = 'Average submission delay: {$a} hour(s)';
$string['factor_quiz_avg_score'] = 'Average quiz score: {$a}/100';
$string['factor_quiz_drop_pct'] = 'Quiz score decline: {$a}%';
$string['factor_course_progress'] = 'Course progress: {$a}%';
$string['factor_total_weeks'] = 'Course duration: {$a} week(s)';
$string['factor_shap_increases'] = 'increases risk (SHAP {$a})';
$string['factor_shap_reduces'] = 'reduces risk (SHAP {$a})';

// Lecturer dashboard UI strings.
$string['timeline_label'] = 'Evaluation Timeline';
$string['timeline_week_badge'] = 'Wk {$a->current} / {$a->total}';
$string['timeline_none_badge'] = 'Not evaluated';
$string['timeline_start'] = 'Wk 1';
$string['timeline_end'] = 'Wk {$a}';
$string['timeline_aria'] = 'Evaluation timeline progress: week {$a->current} of {$a->total}';

$string['severity_filter_label'] = 'Severity Filter';
$string['filter_all'] = 'All';
$string['filter_high'] = 'High';
$string['filter_med'] = 'Med';
$string['filter_low'] = 'Low';
$string['filter_item_label'] = '{$a->label} ({$a->count})';

$string['kpi_total_enrolled'] = 'Total Enrolled';
$string['kpi_total_enrolled_sub'] = 'Active enrolled students';
$string['kpi_high_risk'] = 'High Risk';
$string['kpi_high_risk_pct'] = '{$a}%';
$string['kpi_high_risk_sub'] = 'Immediate intervention required';
$string['kpi_avg_max_inactivity'] = 'Avg Max Inactivity';
$string['kpi_avg_max_inactivity_tooltip'] = 'Average longest consecutive period without course access, based on each student\'s latest snapshot.';
$string['kpi_avg_max_inactivity_unit'] = 'days';
$string['kpi_avg_max_inactivity_sub'] = 'Cohort median: {$a} days (longest gap)';
$string['kpi_avg_max_inactivity_none'] = 'No snapshot data available';
$string['kpi_value_unavailable'] = '—';

$string['roster_title'] = 'At-Risk Student Roster & AI Diagnostics';
$string['roster_pill_high'] = '{$a} High Risk';
$string['roster_pill_med'] = '{$a} Medium Risk';
$string['search_placeholder'] = 'Search student name or ID...';
$string['search_aria'] = 'Search students by name, ID number, or username';
$string['search_submit'] = 'Search';
$string['search_clear'] = 'Clear search';

$string['btn_export'] = 'Export';
$string['btn_review'] = 'Review';
$string['btn_intervene'] = '1-Click Intervene';
$string['tooltip_export_unavailable'] = 'Export is not available yet.';
$string['tooltip_review_unavailable'] = 'Detailed student review is not available yet.';
$string['tooltip_intervene_unavailable'] = '1-Click Intervene email delivery is not available yet.';

$string['col_student'] = 'Student';
$string['col_risk_level'] = 'Risk Level';
$string['col_key_reasons'] = 'Key Reasons (Top 3 Factors)';
$string['col_actions'] = 'Actions';
$string['student_id_prefix'] = 'ID: {$a}';
$string['risk_badge_with_pct'] = '{$a->label} {$a->pct}%';
$string['no_reasons'] = 'No contributing factors recorded.';

$string['showing_range_all'] = 'Showing {$a->from} to {$a->to} of {$a->total} students';
$string['showing_range_high'] = 'Showing {$a->from} to {$a->to} of {$a->total} high-risk students';
$string['showing_range_med'] = 'Showing {$a->from} to {$a->to} of {$a->total} medium-risk students';
$string['showing_range_low'] = 'Showing {$a->from} to {$a->to} of {$a->total} low-risk students';
$string['pagination_aria'] = 'Student roster pagination';
$string['pagination_prev'] = 'Previous';
$string['pagination_next'] = 'Next';

$string['empty_title'] = 'No early warning evaluations yet';
$string['empty_description'] = 'No student risk evaluations have been recorded for this course yet. Once the Early Warning evaluation pipeline runs, risk classifications, AI diagnostic factors, and summary metrics will appear here.';
$string['filtered_empty_title'] = 'No matching students found';
$string['filtered_empty_description'] = 'No evaluated students match the selected severity filter or search query.';
$string['btn_clear_filters'] = 'Clear filters';
$string['ai_unavailable_title'] = 'Early Warning AI service unavailable';

<?php
/**
 * modules/attendance/export.php — Attendance CSV / Excel export
 * ────────────────────────────────────────────────────────────────
 * Downloads the attendance report EXACTLY as currently filtered on
 * modules/attendance/index.php, so an export of "Academic Year = 2026 AND
 * Attendance >= 10" contains only those participants.
 *
 * SECURITY — enforced server-side on every request, never by a hidden button:
 *   • requires a logged-in session (requireLogin)
 *   • mentors, partners and participants are rejected with 403: viewing is
 *     allowed for mentors, downloading is not
 *   • an unapproved facilitator is rejected
 *   • the dataset is re-scoped server-side by attendanceScopeClause(), so the
 *     export can never contain rows the viewer cannot see on screen
 *
 * ?format=csv    → text/csv  (UTF-8 BOM, RFC-4180 escaping)
 * ?format=xlsx   → a real Excel workbook
 * ?detail=1      → one row per attendance EVENT (date + time included)
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();

$role = (string)$u['role_slug'];

// Only admin and approved facilitators may download. Mentors may view but not export.
$allowed = in_array($role, ['super_admin', 'director', 'dept_manager'], true)
        || ($role === 'facilitator' && $u['approval_status'] === 'approved');
if (!$allowed) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

ensureAttendanceSchema();

$format = (string)($_GET['format'] ?? 'csv');
$format = in_array($format, ['csv', 'xlsx'], true) ? $format : 'csv';
$detail = ($_GET['detail'] ?? '') === '1';

$filters = attendanceFiltersFromRequest($_GET);
$stamp   = date('Ymd-His');

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, private');

// ── Detailed export: one row per attendance event (date + time) ──
if ($detail) {
    $summary = attendanceSummaryReport($u, $filters, 1, 1);
    if (!$summary['total']) {
        flash('error', 'There is no attendance data matching the current filters.');
        redirect(APP_URL . '/modules/attendance/index.php');
    }

    // Page through the scoped, filtered set so a large report still exports.
    $header = ['Rank', 'Full Name', 'Telephone', 'Email', 'Academic Year', 'Level',
               'Total Attendance', 'Courses/Sessions Attended',
               'Date', 'Time', 'Course/Session', 'Source', 'Status'];
    $rows   = [];
    $perPage = 100;
    $pages   = (int)ceil($summary['total'] / $perPage);

    for ($p = 1; $p <= $pages; $p++) {
        $chunk = attendanceSummaryReport($u, $filters, $p, $perPage);
        foreach ($chunk['rows'] as $r) {
            $events = attendanceDetailFor($u, (int)$r['user_id'], 200);
            foreach ($events as $ev) {
                $item = trim((string)($ev['course_title'] ?: $ev['session_title']));
                $ts   = strtotime((string)$ev['join_time']);
                $rows[] = [
                    (int)$r['rank'],
                    trim($r['first_name'] . ' ' . $r['last_name']),
                    $r['phone'] ?: '',
                    $r['email'],
                    attendanceYearLabel($r),
                    attendanceLevelLabel($r),
                    (int)$r['total_attendance'],
                    $r['attended_items'] ?: '',
                    $ts ? date('Y-m-d', $ts) : '',
                    $ts ? date('H:i:s', $ts) : '',
                    $item,
                    attendanceSourceLabel($ev['source']),
                    ucfirst((string)$ev['status']),
                ];
            }
        }
    }

    $name = "yei_attendance_detailed_{$stamp}." . $format;
    if ($format === 'xlsx') sendAttendanceXlsx('Detailed Attendance', $header, $rows, $name);
    sendAttendanceCsv($header, $rows, $name);
}

// ── Summary export: one row per attendee (the main report) ──
$header = ['Rank', 'Full Name', 'Telephone', 'Email', 'Academic Year', 'Level',
           'Total Attendance', 'Courses/Sessions Attended'];
$rows   = [];
$perPage = 100;
$first   = attendanceSummaryReport($u, $filters, 1, $perPage);
$pages   = (int)ceil($first['total'] / $perPage);

for ($p = 1; $p <= max(1, $pages); $p++) {
    $chunk = ($p === 1) ? $first : attendanceSummaryReport($u, $filters, $p, $perPage);
    foreach ($chunk['rows'] as $r) {
        $rows[] = [
            (int)$r['rank'],
            trim($r['first_name'] . ' ' . $r['last_name']),
            $r['phone'] ?: '',
            $r['email'],
            attendanceYearLabel($r),
            attendanceLevelLabel($r),
            (int)$r['total_attendance'],
            $r['attended_items'] ?: '',
        ];
    }
}

$name = "yei_attendance_{$stamp}." . $format;
if ($format === 'xlsx') sendAttendanceXlsx('Attendance Report', $header, $rows, $name);
sendAttendanceCsv($header, $rows, $name);
<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Every screen of the app in one place: its address, name, one-line explanation, view and script.
 * The menu, the page headings, the Setup hub and PageController all read from here, so a new
 * screen is added by adding one line (and its view).
 *
 * cycle: the page works on one exam, so the exam picker is shown at the top.
 */
final class Pages
{
    private const ALL = ['EXAM_CELL', 'DEPT_COORDINATOR'];
    private const CELL = ['EXAM_CELL'];

    /** Menu sections of the Exam Cell, in working order. */
    public const SECTIONS = [
        'datesheets' => ['label' => 'Date sheets', 'icon' => 'bi-calendar3'],
        'seating' => ['label' => 'Seating', 'icon' => 'bi-grid-3x3-gap'],
        'duties' => ['label' => 'Invigilation duties', 'icon' => 'bi-person-badge'],
        'reports' => ['label' => 'Letters & reports', 'icon' => 'bi-printer'],
    ];

    /** Groups on the Setup page. */
    public const SETUP_GROUPS = [
        'exam' => 'Check these before every exam',
        'university' => 'Change only when the university changes',
        'system' => 'Accounts and records',
    ];

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'home' => ['path' => '/dashboard', 'label' => 'Home', 'icon' => 'bi-house', 'title' => 'Home', 'hint' => '', 'view' => 'dashboard', 'script' => 'dashboard.js', 'roles' => self::ALL, 'cycle' => true],

            // ---- Date sheets
            'papers' => ['path' => '/datesheets', 'section' => 'datesheets', 'label' => 'All papers', 'icon' => 'bi-list-ul', 'title' => 'All papers', 'hint' => 'Every paper on the date sheet. Find one to change or delete it.', 'view' => 'papers', 'script' => 'datesheet.js', 'roles' => self::ALL, 'cycle' => true],
            'paper-add' => ['path' => '/entries/new', 'section' => 'datesheets', 'label' => 'Add a paper', 'icon' => 'bi-plus-circle', 'title' => 'Add a paper', 'hint' => 'Put one paper on the date sheet. Clashes are checked as you type.', 'view' => 'entry-form', 'script' => 'entry-form.js', 'roles' => self::ALL, 'cycle' => false],
            'papers-upload' => ['path' => '/datesheets/upload', 'section' => 'datesheets', 'label' => 'Upload from Excel', 'icon' => 'bi-cloud-upload', 'title' => 'Upload papers from Excel', 'hint' => 'Add many papers at once with the Excel template.', 'view' => 'papers-upload', 'script' => 'datesheet.js', 'roles' => self::ALL, 'cycle' => true],
            'print-program' => ['path' => '/datesheets/program', 'section' => 'datesheets', 'label' => 'Print date sheets', 'icon' => 'bi-file-earmark-pdf', 'title' => 'Print date sheets', 'hint' => 'Preview or download the official date sheet PDFs.', 'view' => 'program-datesheet', 'script' => 'program-datesheet.js', 'roles' => self::ALL, 'cycle' => true],
            'print-single' => ['path' => '/datesheets/print', 'section' => 'datesheets', 'parent' => 'print-program', 'label' => 'One semester or one day', 'title' => 'Print date sheets', 'hint' => 'Preview or download the official date sheet PDFs.', 'view' => 'papers-print', 'script' => 'datesheet.js', 'roles' => self::ALL, 'cycle' => true],
            'consolidated' => ['path' => '/consolidated', 'section' => 'datesheets', 'label' => 'Whole university', 'icon' => 'bi-table', 'title' => 'Whole university date sheet', 'hint' => 'All departments together, with the combined Excel and PDF downloads.', 'view' => 'consolidated', 'script' => 'consolidated.js', 'roles' => self::CELL, 'cycle' => true],

            // ---- Seating
            'rolls' => ['path' => '/seating/rolls', 'section' => 'seating', 'label' => 'Roll lists', 'icon' => 'bi-person-lines-fill', 'title' => 'Roll lists', 'hint' => 'Upload the roll numbers of each programme. They are printed on the seats, so do this before allotting.', 'view' => 'seating/rolls', 'script' => 'duties.js', 'roles' => self::CELL, 'cycle' => true],
            'seating' => ['path' => '/seating', 'section' => 'seating', 'label' => 'Rooms & seats', 'icon' => 'bi-door-open', 'title' => 'Rooms & seats', 'hint' => 'Tick the rooms you will use, then let the app seat every session.', 'view' => 'seating/allot', 'script' => 'duties.js', 'roles' => self::CELL, 'cycle' => true],
            'seat-print' => ['path' => '/seating/print', 'section' => 'seating', 'label' => 'Print seating plan', 'icon' => 'bi-file-earmark-pdf', 'title' => 'Print seating plan', 'hint' => 'Room notices with the roll number on every seat.', 'view' => 'seating/print', 'script' => 'duties.js', 'roles' => self::CELL, 'cycle' => true],

            // ---- Invigilation duties
            'supdt' => ['path' => '/duties/superintendents', 'section' => 'duties', 'label' => 'Superintendents', 'icon' => 'bi-award', 'title' => 'Superintendents', 'hint' => 'One Superintendent for the whole exam and one Deputy for each centre. Choose them before making the duties.', 'view' => 'duties/superintendents', 'script' => 'duties.js', 'roles' => self::CELL, 'cycle' => true],
            'leave' => ['path' => '/duties/leave', 'section' => 'duties', 'label' => 'Staff on leave', 'icon' => 'bi-calendar-x', 'title' => 'Staff on leave', 'hint' => 'These staff get no duty on the days you mark here.', 'view' => 'duties/leave', 'script' => 'duties.js', 'roles' => self::CELL, 'cycle' => true],
            'rules' => ['path' => '/duties/rules', 'section' => 'duties', 'label' => 'Duty rules', 'icon' => 'bi-sliders', 'title' => 'Duty rules', 'hint' => 'How many teachers a room needs and how many duties a person can get. The usual values are already filled in.', 'view' => 'duties/rules', 'script' => 'duties.js', 'roles' => self::CELL, 'cycle' => true],
            'duties' => ['path' => '/duties', 'section' => 'duties', 'label' => 'Duty chart', 'icon' => 'bi-grid-3x3-gap', 'title' => 'Duty chart', 'hint' => 'Make the duties, change them by hand, then publish. Click a name to replace, swap or remove that person.', 'view' => 'duties/chart', 'script' => 'duties.js', 'roles' => self::CELL, 'cycle' => true],
            'reappear' => ['path' => '/duties/reappear', 'section' => 'duties', 'label' => 'Re-appear duties', 'icon' => 'bi-arrow-repeat', 'title' => 'Re-appear duties', 'hint' => 'Invigilators for re-appear papers are chosen by hand. Making the duty chart never changes them.', 'view' => 'duties/reappear', 'script' => 'duties.js', 'roles' => self::CELL, 'cycle' => true],

            // ---- Letters & reports
            'letters' => ['path' => '/duties/letters', 'section' => 'reports', 'label' => 'Duty letters', 'icon' => 'bi-envelope-paper', 'title' => 'Duty letters', 'hint' => 'Email or print each person’s duty letter, and see who has received theirs.', 'view' => 'duties/letters', 'script' => 'duties.js', 'roles' => self::CELL, 'cycle' => true],
            'attendance' => ['path' => '/duties/attendance', 'section' => 'reports', 'label' => 'Attendance sheets', 'icon' => 'bi-pen', 'title' => 'Attendance sheets', 'hint' => 'Sheets for invigilators to sign, one page per centre per session.', 'view' => 'duties/attendance', 'script' => 'duties.js', 'roles' => self::CELL, 'cycle' => true],
            'summary' => ['path' => '/duties/summary', 'section' => 'reports', 'label' => 'Centre summaries', 'icon' => 'bi-clipboard-data', 'title' => 'Centre summaries', 'hint' => 'Day-by-day counts for the Superintendent and for each Deputy Superintendent.', 'view' => 'duties/summary', 'script' => 'duties.js', 'roles' => self::CELL, 'cycle' => true],
            'remuneration' => ['path' => '/duties/remuneration', 'section' => 'reports', 'label' => 'Remuneration', 'icon' => 'bi-cash-coin', 'title' => 'Remuneration', 'hint' => 'Payment forms for staff who have finished all their duties.', 'view' => 'duties/remuneration', 'script' => 'duties.js', 'roles' => self::CELL, 'cycle' => true],

            // ---- Setup
            'setup' => ['path' => '/admin', 'label' => 'Setup', 'icon' => 'bi-gear', 'title' => 'Setup', 'hint' => 'Lists and settings the rest of the app depends on.', 'view' => 'setup', 'script' => null, 'roles' => self::CELL, 'cycle' => false],
            'setup-sessions-cycles' => self::setup('sessions-cycles', 'exam', 'Exams & deadlines', 'bi-calendar-event', 'Create an exam, set its dates and the last day for departments to submit papers.'),
            'setup-rooms' => self::setup('rooms', 'exam', 'Rooms', 'bi-door-open', 'Exam rooms, their desks and how many students each one seats.'),
            'setup-staff' => self::setup('staff', 'exam', 'Duty staff', 'bi-people', 'Teachers who can be given invigilation duty, with their email addresses.'),
            'setup-departments' => self::setup('departments', 'university', 'Departments', 'bi-building', 'Names and codes of departments.'),
            'setup-programs' => self::setup('programs', 'university', 'Programmes', 'bi-mortarboard', 'Programmes of each department and their number of semesters.'),
            'setup-time-slots' => self::setup('time-slots', 'university', 'Exam timings', 'bi-clock', 'Morning and evening session timings.'),
            'setup-branding' => self::setup('branding', 'university', 'Letterhead & signature', 'bi-vector-pen', 'Logo, Controller’s name and signature printed on every PDF.'),
            'setup-users' => self::setup('users', 'system', 'User accounts', 'bi-person-lock', 'Department coordinators who can log in. Reset a password here.'),
            'setup-audit-log' => self::setup('audit-log', 'system', 'Activity log', 'bi-clock-history', 'Who changed what, and when.'),
        ];
    }

    private static function setup(string $tab, string $group, string $label, string $icon, string $hint): array
    {
        return [
            'path' => '/admin/' . $tab, 'parent' => 'setup', 'setup_group' => $group, 'tab' => $tab, 'label' => $label, 'icon' => $icon,
            'title' => $label, 'hint' => $hint, 'view' => 'admin', 'script' => 'admin.js', 'roles' => self::CELL, 'cycle' => false,
        ];
    }

    public static function get(string $key): array
    {
        return self::all()[$key] + ['key' => $key, 'section' => null, 'parent' => null, 'icon' => ''];
    }

    /** Pages shown in the menu for this role: top-level ones and those of the sections. */
    public static function menu(string $role): array
    {
        return array_filter(self::all(), static fn (array $p) => empty($p['parent']) && in_array($role, $p['roles'], true));
    }
}

<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\AuditService;
use App\Services\DutyAttendanceService;
use App\Services\DutyExportService;
use App\Services\DutyLetterMailService;
use App\Services\DutyRemunerationService;
use App\Services\DutyService;
use App\Services\PdfService;
use App\Services\SeatingService;

/** Invigilation duty roster API (EXAM_CELL only). Business rules live in DutyService. */
class DutyController
{
    private static function cycleId(Request $request): int
    {
        $data = Validator::validate(['cycle_id' => $request->input('cycle_id')], ['cycle_id' => ['required', 'int', 'min:1']]);
        return $data['cycle_id'];
    }

    private static function slotParams(Request $request): array
    {
        return Validator::validate([
            'exam_date' => $request->input('exam_date'),
            'time_slot_id' => $request->input('time_slot_id'),
        ], [
            'exam_date' => ['required', 'date'],
            'time_slot_id' => ['required', 'int', 'min:1'],
        ]);
    }

    private static function force(Request $request): bool
    {
        return in_array($request->input('force'), [true, 1, '1', 'true'], true);
    }

    /** True for a re-appear session (manual duties only). */
    private static function reappear(Request $request): bool
    {
        return in_array($request->input('reappear'), [true, 1, '1', 'true'], true);
    }

    private static function audit(array $user, string $action, ?string $entityId, ?array $details, Request $request): void
    {
        AuditService::log((int) $user['id'], $action, 'duty_rosters', $entityId, $details, $request->ip);
    }

    public function index(Request $request): void
    {
        Auth::requireRole('EXAM_CELL');
        Response::json(DutyRemunerationService::annotate(DutyLetterMailService::annotate(DutyService::overview(self::cycleId($request)))));
    }

    /**
     * Emails one staff member their duty letter (PDF attached). The page calls this once per
     * person, so a large batch shows progress and never hits the request time limit.
     */
    public function emailLetter(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $overview = self::overviewWithDuties($request);
        $data = Validator::validate($request->all(), ['staff_id' => ['required', 'int', 'min:1']]);
        $extras = pdf_extras($user, $request->all()); // optional serial / note, same rules as the PDF downloads
        $cc = DutyLetterMailService::parseCc($request->all()['cc'] ?? '');
        $status = DutyLetterMailService::send($overview, $data['staff_id'], $extras, (int) $user['id'], $cc);
        self::audit($user, 'DUTY_EMAIL_LETTER', (string) $overview['roster']['id'],
            ['staff_id' => $data['staff_id'], 'status' => $status['status'], 'error' => $status['error'], 'cc' => $cc], $request);
        Response::json($status);
    }

    /** Reserve duties count for remuneration unless reserve=0 / false is sent. */
    private static function withReserve(Request $request): bool
    {
        return !in_array($request->input('reserve'), [false, 0, '0', 'false'], true);
    }

    /** Emails one person their filled-in remuneration form; called once per person, like emailLetter(). */
    public function emailRemuneration(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $overview = self::overviewWithDuties($request);
        $data = Validator::validate($request->all(), ['staff_id' => ['required', 'int', 'min:1']]);
        $withReserve = self::withReserve($request);
        $status = DutyRemunerationService::send($overview, $data['staff_id'], $withReserve, (int) $user['id']);
        self::audit($user, 'DUTY_EMAIL_REMUNERATION', (string) $overview['roster']['id'],
            ['staff_id' => $data['staff_id'], 'reserve' => $withReserve, 'status' => $status['status'], 'error' => $status['error']], $request);
        Response::json($status);
    }

    /** Remuneration forms of everyone whose duties are all over; ?staff_id= limits it to one person. */
    public function remunerationPdf(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $overview = self::overviewWithDuties($request);
        $withReserve = self::withReserve($request);
        $staffId = (int) $request->queryParam('staff_id');
        $forms = [];
        foreach ($overview['staff_load'] as $person) {
            if (($staffId === 0 || $person['staff_id'] === $staffId) && DutyRemunerationService::isComplete($person, $withReserve)) {
                $forms[] = DutyRemunerationService::form($person, $withReserve);
            }
        }
        if (!$forms) {
            throw new HttpException(404, 'NOT_FOUND', $staffId ? 'This staff member has not completed their duties' : 'Nobody has completed all their duties yet');
        }
        $pdf = PdfService::renderRemunerationPdf($overview, $forms);
        self::audit($user, 'DUTY_EXPORT_REMUNERATION', (string) $overview['roster']['id'], ['staff' => count($forms), 'reserve' => $withReserve], $request);
        $name = $staffId
            ? 'CUJ_Remuneration_Form_' . preg_replace('/[^a-z0-9]+/i', '_', $forms[0]['person']['employee_code']) . '.pdf'
            : 'CUJ_Remuneration_Forms_' . self::fileLabel($overview['cycle']) . '.pdf';
        Response::streamPdf($pdf, $name, false);
    }

    public function updateSettings(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $data = Validator::validate($request->all(), DutyService::SETTINGS_RULES);
        if (array_key_exists('rotation_departments', $request->all())) {
            $data['rotation_departments'] = DutyService::rotationDepartmentsValue($request->input('rotation_departments'));
        }
        $roster = DutyService::updateSettings($cycleId, $data);
        self::audit($user, 'DUTY_SETTINGS', (string) $roster['id'], $data + ['cycle_id' => $cycleId], $request);
        Response::json($roster);
    }

    public function generate(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $result = DutyService::generate($cycleId, (int) $user['id']);
        self::audit($user, 'DUTY_GENERATE', null, ['cycle_id' => $cycleId] + array_diff_key($result, ['short_slots' => 1]), $request);
        Response::json($result);
    }

    public function setStatus(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $data = Validator::validate($request->all(), ['status' => ['required', 'in:DRAFT,PUBLISHED']]);
        $roster = DutyService::setStatus($cycleId, $data['status']);
        self::audit($user, $data['status'] === 'PUBLISHED' ? 'DUTY_PUBLISH' : 'DUTY_UNPUBLISH', (string) $roster['id'], ['cycle_id' => $cycleId], $request);
        Response::json($roster);
    }

    public function setSlotOverride(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $slot = self::slotParams($request);
        $raw = $request->input('required');
        $required = null;
        if ($raw !== null && $raw !== '') {
            $required = Validator::validate(['required' => $raw], ['required' => ['int', 'min:0', 'max:500']])['required'];
        }
        DutyService::setSlotOverride($cycleId, $slot['exam_date'], $slot['time_slot_id'], $required);
        self::audit($user, 'DUTY_SLOT_OVERRIDE', null, $slot + ['cycle_id' => $cycleId, 'required' => $required], $request);
        Response::json(['ok' => true]);
    }

    public function candidates(Request $request): void
    {
        Auth::requireRole('EXAM_CELL');
        $slot = self::slotParams($request);
        Response::json(DutyService::candidates(self::cycleId($request), $slot['exam_date'], $slot['time_slot_id'], self::reappear($request)));
    }

    public function addAssignment(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $slot = self::slotParams($request);
        $data = Validator::validate($request->all(), [
            'staff_id' => ['required', 'int', 'min:1'],
            'role' => ['in:' . implode(',', DutyService::ROLES)],
            'room_id' => ['int', 'min:1'],
            'centre' => ['string', 'max:' . DutyService::CENTRE_MAX],
        ]);
        $role = $data['role'] ?? 'INVIGILATOR';
        $centre = isset($data['centre']) && trim((string) $data['centre']) !== '' ? trim((string) $data['centre']) : null;
        $id = DutyService::addAssignment($cycleId, $slot['exam_date'], $slot['time_slot_id'], $data['staff_id'], $role, $data['room_id'] ?? null,
            self::force($request), (int) $user['id'], $centre, self::reappear($request));
        AuditService::log((int) $user['id'], 'DUTY_ADD', 'duty_assignments', (string) $id, $slot + $data + ['cycle_id' => $cycleId, 'reappear' => self::reappear($request)], $request->ip);
        Response::json(['id' => $id], 201);
    }

    /** Deputy Superintendent of one centre for the whole cycle; staff_id null/empty removes them. */
    public function setCentreDeputy(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $data = Validator::validate($request->all(), [
            'centre' => ['required', 'string', 'max:' . DutyService::CENTRE_MAX],
            'staff_id' => ['int', 'min:1'],
        ]);
        $result = DutyService::setCentreDeputy($cycleId, trim((string) $data['centre']), $data['staff_id'] ?? null, (int) $user['id']);
        self::audit($user, 'DUTY_CENTRE_DEPUTY', null, $result + ['cycle_id' => $cycleId], $request);
        Response::json($result);
    }

    /** Superintendent of the whole examination; staff_id null/empty clears it. */
    public function setSuperintendent(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $data = Validator::validate($request->all(), ['staff_id' => ['int', 'min:1']]);
        $result = DutyService::setSuperintendent($cycleId, $data['staff_id'] ?? null);
        self::audit($user, 'DUTY_SUPERINTENDENT', null, $result + ['cycle_id' => $cycleId], $request);
        Response::json($result);
    }

    public function replaceAssignment(Request $request, array $params): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $data = Validator::validate($request->all(), ['staff_id' => ['required', 'int', 'min:1']]);
        $result = DutyService::replaceAssignment((int) $params['id'], $data['staff_id'], self::force($request));
        AuditService::log((int) $user['id'], 'DUTY_REPLACE', 'duty_assignments', $params['id'], $result, $request->ip);
        Response::json($result);
    }

    public function swapAssignments(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $data = Validator::validate($request->all(), ['a_id' => ['required', 'int', 'min:1'], 'b_id' => ['required', 'int', 'min:1']]);
        $result = DutyService::swapAssignments($data['a_id'], $data['b_id'], self::force($request));
        AuditService::log((int) $user['id'], 'DUTY_SWAP', 'duty_assignments', null, $result, $request->ip);
        Response::json($result);
    }

    public function removeAssignment(Request $request, array $params): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $removed = DutyService::removeAssignment((int) $params['id']);
        AuditService::log((int) $user['id'], 'DUTY_REMOVE', 'duty_assignments', $params['id'], [
            'staff_id' => $removed['staff_id'], 'exam_date' => $removed['exam_date'], 'time_slot_id' => $removed['time_slot_id'],
        ], $request->ip);
        Response::json(['ok' => true]);
    }

    // ---- Seating allotment ----------------------------------------------------------------

    /** Replace one session's seating from the page: rooms = [{room, students, courses?, centre?}, ...] ([] clears it). */
    public function setSeating(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $slot = self::slotParams($request);
        $rooms = $request->input('rooms');
        if (!is_array($rooms) || count($rooms) > 500) {
            throw new HttpException(422, 'VALIDATION', 'Validation failed', ['rooms' => 'Send a list of rooms']);
        }
        $clean = [];
        $errors = [];
        foreach (array_values($rooms) as $i => $r) {
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($r['room'] ?? '')));
            $students = $r['students'] ?? null;
            if ($name === '' || mb_strlen($name) > DutyService::ROOM_NAME_MAX) {
                $errors["rooms.{$i}.room"] = 'Room / class name is required (max ' . DutyService::ROOM_NAME_MAX . ' characters)';
            }
            if (!is_numeric($students) || (int) $students != $students || $students < 1 || $students > DutyService::ROOM_STUDENTS_MAX) {
                $errors["rooms.{$i}.students"] = 'Students must be a whole number from 1 to ' . DutyService::ROOM_STUDENTS_MAX;
            }
            $codes = trim((string) ($r['courses'] ?? ''));
            if (mb_strlen($codes) > 1000) {
                $errors["rooms.{$i}.courses"] = 'Too many course codes';
            }
            $centre = trim((string) preg_replace('/\s+/u', ' ', (string) ($r['centre'] ?? '')));
            if (mb_strlen($centre) > DutyService::CENTRE_MAX) {
                $errors["rooms.{$i}.centre"] = 'Centre name is too long (max ' . DutyService::CENTRE_MAX . ' characters)';
            }
            $clean[] = [$name, (int) $students, $codes, $centre];
        }
        if ($errors) {
            throw new HttpException(422, 'VALIDATION', 'Check the highlighted rooms', $errors);
        }
        $result = DutyService::replaceSeating($cycleId, [$slot + ['rooms' => $clean]]);
        self::audit($user, 'DUTY_SEATING_SET', null, $slot + ['cycle_id' => $cycleId, 'rooms' => count($clean)], $request);
        Response::json($result);
    }

    public function seatingTemplate(Request $request): void
    {
        Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx(SeatingService::template($cycleId));
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="Seating_Allotment_' . self::fileLabel(DutyService::cycle($cycleId)) . '.xlsx"');
        header('Cache-Control: no-store');
        $writer->save('php://output');
        exit;
    }

    public function importSeating(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $dryRun = (string) $request->input('dry_run', 'false') === 'true';
        $result = SeatingService::import($cycleId, $_FILES['file'] ?? [], $dryRun);
        if (!$dryRun) {
            self::audit($user, 'DUTY_SEATING_IMPORT', null, ['cycle_id' => $cycleId, 'slots' => $result['slots'], 'rooms' => $result['rooms']], $request);
        }
        Response::json($result, $dryRun ? 200 : 201);
    }

    // ---- Unavailability -----------------------------------------------------------------

    public function listUnavailability(Request $request): void
    {
        Auth::requireRole('EXAM_CELL');
        Response::json(DutyService::listUnavailability(self::cycleId($request)));
    }

    public function addUnavailability(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $data = Validator::validate($request->all(), [
            'staff_id' => ['required', 'int', 'min:1'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date'],
            'time_slot_id' => ['int', 'min:1'],
            'reason' => ['string', 'max:200'],
        ]);
        $result = DutyService::addUnavailability($data, (int) $user['id']);
        AuditService::log((int) $user['id'], 'DUTY_UNAVAILABLE_ADD', 'staff_unavailability', (string) $result['id'], $data, $request->ip);
        Response::json($result, 201);
    }

    public function deleteUnavailability(Request $request, array $params): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        DutyService::deleteUnavailability((int) $params['id']);
        AuditService::log((int) $user['id'], 'DUTY_UNAVAILABLE_DELETE', 'staff_unavailability', $params['id'], null, $request->ip);
        Response::json(['ok' => true]);
    }

    // ---- Exports ------------------------------------------------------------------------

    private static function overviewWithDuties(Request $request): array
    {
        $overview = DutyService::overview(self::cycleId($request));
        if ($overview['totals']['assigned'] === 0) {
            throw new HttpException(404, 'NOT_FOUND', 'No duties assigned yet. Generate the roster first.');
        }
        return $overview;
    }

    private static function fileLabel(array $cycle): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/i', '_', $cycle['title'] . ' ' . $cycle['month_year']), '_');
    }

    public function excel(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $overview = self::overviewWithDuties($request);
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx(DutyExportService::workbook($overview));
        AuditService::log((int) $user['id'], 'DUTY_EXPORT_EXCEL', 'duty_rosters', (string) $overview['roster']['id'], null, $request->ip);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="CUJ_Invigilation_Duties_' . self::fileLabel($overview['cycle']) . '.xlsx"');
        header('Cache-Control: no-store');
        $writer->save('php://output');
        exit;
    }

    public function chartPdf(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $overview = self::overviewWithDuties($request);
        $extras = pdf_extras($user, $request->query);
        $pdf = PdfService::renderDutyChartPdf($overview, $extras);
        AuditService::log((int) $user['id'], 'DUTY_EXPORT_CHART', 'duty_rosters', (string) $overview['roster']['id'], ['serial' => $extras['serial']], $request->ip);
        Response::streamPdf($pdf, 'CUJ_Duty_Chart_' . self::fileLabel($overview['cycle']) . '.pdf', false);
    }

    /**
     * Optional attendance filter from ?date=YYYY-MM-DD&slot_id=&centre=; throws when no page matches.
     * @return array{0: array{date:?string, slot_id:?int, centre:?string}, 1: string} the filter and a file-name suffix
     */
    private static function attendanceFilter(Request $request, array $overview): array
    {
        $q = $request->query;
        $date = is_string($q['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $q['date']) ? $q['date'] : null;
        $slotId = isset($q['slot_id']) && ctype_digit((string) $q['slot_id']) ? (int) $q['slot_id'] : null;
        $centre = is_string($q['centre'] ?? null) && trim($q['centre']) !== '' ? trim($q['centre']) : null;
        $filter = ['date' => $date, 'slot_id' => $slotId, 'centre' => $centre];
        $pages = DutyAttendanceService::pages($overview, $filter);
        if (!$pages) {
            throw new HttpException(404, 'NOT_FOUND', 'No attendance sheet matches this day / session / centre');
        }
        $suffix = '';
        if ($date !== null) {
            $suffix .= '_' . ddmmyyyy($date);
        }
        if ($slotId !== null) {
            $suffix .= '_' . DutyAttendanceService::sessionName($pages[0]['s']);
        }
        if ($centre !== null) {
            $suffix .= '_' . $centre;
        }
        return [$filter, trim((string) preg_replace('/[^a-z0-9]+/i', '_', $suffix), '_')];
    }

    /**
     * Date-wise counts per centre. ?for=supdt (all centres, for the Superintendent), ?for=deputies (one
     * page per Deputy, own centre) or ?for=centre&centre=X (that centre's Deputy); optional ?date=YYYY-MM-DD.
     */
    public function centreSummaryPdf(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $overview = self::overviewWithDuties($request);
        $q = $request->query;
        $for = in_array($q['for'] ?? null, ['supdt', 'deputies', 'centre'], true) ? $q['for'] : 'supdt';
        $date = is_string($q['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $q['date']) ? $q['date'] : null;
        $base = ['date' => $date];

        $sections = [];
        if ($for === 'supdt') {
            $sections[] = ['for' => 'Superintendent', 'person' => $overview['superintendent'] ?? null, 'centre' => null,
                'rows' => DutyAttendanceService::centreSummary($overview, $base)];
        } else {
            $want = $for === 'centre' && is_string($q['centre'] ?? null) ? mb_strtolower(trim($q['centre'])) : null;
            foreach ($overview['centre_deputies'] as $c) {
                if (!$c['in_use'] || ($want !== null && mb_strtolower($c['centre']) !== $want)) {
                    continue;
                }
                $rows = DutyAttendanceService::centreSummary($overview, $base + ['centre' => $c['centre']]);
                if ($rows || $want !== null) {
                    $sections[] = ['for' => 'Deputy Superintendent', 'person' => $c['deputy'], 'centre' => $c['centre'], 'rows' => $rows];
                }
            }
        }
        if (!$sections || ($for === 'supdt' && !$sections[0]['rows'])) {
            throw new HttpException(404, 'NOT_FOUND', 'Nothing to show for this choice' . ($date !== null ? ' on ' . ddmmyyyy($date) : ''));
        }

        $extras = pdf_extras($user, $q);
        $pdf = PdfService::renderCentreSummaryPdf($overview, $sections, $date !== null ? ddmmyyyy($date) . ' (' . weekday_of($date) . ')' : null, $extras);
        AuditService::log((int) $user['id'], 'DUTY_EXPORT_CENTRE_SUMMARY', 'duty_rosters', (string) $overview['roster']['id'],
            ['for' => $for, 'centre' => $q['centre'] ?? null, 'date' => $date, 'serial' => $extras['serial']], $request->ip);
        $who = $for === 'supdt' ? 'Superintendent' : ($for === 'deputies' ? 'All_Deputies' : 'Deputy_' . $sections[0]['centre']);
        $name = 'CUJ_Centre_Summary_' . $who . ($date !== null ? '_' . ddmmyyyy($date) : '') . '_' . self::fileLabel($overview['cycle']);
        Response::streamPdf($pdf, trim((string) preg_replace('/[^a-z0-9]+/i', '_', $name), '_') . '.pdf', false);
    }

    public function attendancePdf(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $overview = self::overviewWithDuties($request);
        [$filter, $suffix] = self::attendanceFilter($request, $overview);
        $extras = pdf_extras($user, $request->query);
        $pdf = PdfService::renderDutyAttendancePdf($overview, $extras, $filter);
        AuditService::log((int) $user['id'], 'DUTY_EXPORT_ATTENDANCE', 'duty_rosters', (string) $overview['roster']['id'], ['serial' => $extras['serial']] + $filter, $request->ip);
        Response::streamPdf($pdf, 'CUJ_Invigilator_Attendance_' . self::fileLabel($overview['cycle']) . ($suffix !== '' ? '_' . $suffix : '') . '.pdf', false);
    }

    public function attendanceExcel(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $overview = self::overviewWithDuties($request);
        [$filter, $suffix] = self::attendanceFilter($request, $overview);
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx(DutyAttendanceService::workbook($overview, $filter));
        AuditService::log((int) $user['id'], 'DUTY_EXPORT_ATTENDANCE_EXCEL', 'duty_rosters', (string) $overview['roster']['id'], $filter, $request->ip);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="CUJ_Invigilator_Attendance_' . self::fileLabel($overview['cycle']) . ($suffix !== '' ? '_' . $suffix : '') . '.xlsx"');
        header('Cache-Control: no-store');
        $writer->save('php://output');
        exit;
    }

    /** One letter per staff member on duty; ?staff_id= limits it to one person. */
    public function lettersPdf(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $overview = self::overviewWithDuties($request);
        $staffId = $request->queryParam('staff_id');
        $staff = array_values(array_filter($overview['staff_load'], fn ($s) => DutyService::hasLetter($s)
            && ($staffId === null || $staffId === '' || $s['staff_id'] === (int) $staffId)));
        if (!$staff) {
            throw new HttpException(404, 'NOT_FOUND', 'This staff member has no duties in this roster');
        }
        $extras = pdf_extras($user, $request->query);
        // Each letter gets its own serial counting up from the typed one; kept once the roster is published.
        $extras['serials'] = \App\Services\DutyLetterMailService::assignSerials((int) $overview['roster']['id'],
            array_column($staff, 'staff_id'), $extras['serial'], $overview['roster']['status'] === 'PUBLISHED');
        $pdf = PdfService::renderDutyLettersPdf($overview, $staff, $extras);
        AuditService::log((int) $user['id'], 'DUTY_EXPORT_LETTERS', 'duty_rosters', (string) $overview['roster']['id'], ['staff' => count($staff), 'serial' => $extras['serial']], $request->ip);
        $name = count($staff) === 1
            ? 'CUJ_Duty_Letter_' . preg_replace('/[^a-z0-9]+/i', '_', $staff[0]['employee_code']) . '.pdf'
            : 'CUJ_Duty_Letters_' . self::fileLabel($overview['cycle']) . '.pdf';
        Response::streamPdf($pdf, $name, false);
    }
}

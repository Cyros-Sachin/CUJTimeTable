<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\AuditService;
use App\Services\DutyService;
use App\Services\PdfService;
use App\Services\RollService;
use App\Services\RoomService;
use App\Services\SeatPlanService;
use App\Services\SessionCapacityService;

/** Roll lists and the roll-wise seating plan PDF (Duties > Seating plan). */
class SeatPlanController
{
    private static function cycleId(Request $request): int
    {
        return Validator::validate(['cycle_id' => $request->input('cycle_id')], ['cycle_id' => ['required', 'int', 'min:1']])['cycle_id'];
    }

    public function rolls(Request $request): void
    {
        Auth::requireRole('EXAM_CELL');
        Response::json(RollService::summary(self::cycleId($request)));
    }

    public function rollsTemplate(Request $request): void
    {
        Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $cycle = DutyService::cycle($cycleId);
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx(RollService::template($cycleId));
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="Roll_Lists_' . self::fileLabel($cycle) . '.xlsx"');
        header('Cache-Control: no-store');
        $writer->save('php://output');
        exit;
    }

    public function importRolls(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $dryRun = (string) $request->input('dry_run', 'false') === 'true';
        $result = RollService::import($cycleId, $_FILES['file'] ?? [], $dryRun);
        if (!$dryRun) {
            AuditService::log((int) $user['id'], 'ROLL_LIST_IMPORT', 'exam_roll_numbers', null, ['cycle_id' => $cycleId, 'lists' => $result['lists'], 'rolls' => $result['rolls']], $request->ip);
        }
        Response::json($result, $dryRun ? 200 : 201);
    }

    public function clearRolls(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $n = RollService::clear($cycleId);
        AuditService::log((int) $user['id'], 'ROLL_LIST_CLEAR', 'exam_roll_numbers', null, ['cycle_id' => $cycleId, 'rolls' => $n], $request->ip);
        Response::json(['deleted' => $n]);
    }

    /** ?cycle_id=&date=&slot_id=&centre=&room= : a notice per room (one sheet for all days with the same seating); style=detailed: a page per room per session with an Absent column. */
    public function pdf(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $q = $request->query;
        $filter = [
            'date' => is_string($q['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $q['date']) ? $q['date'] : null,
            'slot_id' => isset($q['slot_id']) && ctype_digit((string) $q['slot_id']) ? (int) $q['slot_id'] : null,
            'centre' => is_string($q['centre'] ?? null) && trim($q['centre']) !== '' ? trim($q['centre']) : null,
            'room' => is_string($q['room'] ?? null) && trim($q['room']) !== '' ? trim($q['room']) : null,
        ];
        $overview = DutyService::overview($cycleId);
        $pages = SeatPlanService::pages(DutyService::withSeatMaps($overview), RollService::pools($cycleId), RoomService::all(), $filter);
        if (!$pages) {
            throw new HttpException(404, 'NOT_FOUND', 'No seating to print for this choice. Allot or upload the seating first.');
        }
        $extras = pdf_extras($user, $q);
        $detailed = ($q['style'] ?? '') === 'detailed';
        if ($detailed) {
            usort($pages, fn ($a, $b) => strnatcasecmp($a['centre'], $b['centre']));     // centre by centre, then date and room
            $pdf = PdfService::renderSeatPlanPdf($overview['cycle'], $pages, $extras);
        } else {
            $pages = SeatPlanService::notices($pages);
            $pdf = PdfService::renderSeatNoticePdf($overview['cycle'], $pages, $extras);
        }
        AuditService::log((int) $user['id'], 'SEAT_PLAN_EXPORT', 'duty_rosters', (string) $overview['roster']['id'], $filter + ['pages' => count($pages)], $request->ip);
        $suffix = trim((string) preg_replace('/[^a-z0-9]+/i', '_', implode(' ', array_filter([$filter['date'], $filter['centre'], $filter['room']]))), '_');
        Response::streamPdf($pdf, 'CUJ_Seating_Plan_' . ($detailed ? 'Detailed_' : '') . self::fileLabel($overview['cycle']) . ($suffix !== '' ? '_' . $suffix : '') . '.pdf', false);
    }

    /** Seating capacity sheet per session (Excel): ?cycle_id=&date=&slot_id=&centre= */
    public function capacityExcel(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $q = $request->query;
        $filter = [
            'date' => is_string($q['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $q['date']) ? $q['date'] : null,
            'slot_id' => isset($q['slot_id']) && ctype_digit((string) $q['slot_id']) ? (int) $q['slot_id'] : null,
            'centre' => is_string($q['centre'] ?? null) && trim($q['centre']) !== '' ? trim($q['centre']) : null,
        ];
        $overview = DutyService::overview($cycleId);
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx(SessionCapacityService::workbook($overview, RoomService::all(), $filter));
        AuditService::log((int) $user['id'], 'SESSION_CAPACITY_EXPORT', 'duty_rosters', (string) $overview['roster']['id'], $filter, $request->ip);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $suffix = trim((string) preg_replace('/[^a-z0-9]+/i', '_', implode(' ', array_filter([$filter['date'], $filter['centre']]))), '_');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="Seating_Capacity_by_Session_' . self::fileLabel($overview['cycle']) . ($suffix !== '' ? '_' . $suffix : '') . '.xlsx"');
        header('Cache-Control: no-store');
        $writer->save('php://output');
        exit;
    }

    private static function fileLabel(array $cycle): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/i', '_', $cycle['title'] . ' ' . $cycle['month_year']), '_');
    }
}

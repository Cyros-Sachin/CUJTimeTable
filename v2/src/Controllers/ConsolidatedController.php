<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\AuditService;
use App\Services\EntryService;
use App\Services\ExcelService;
use App\Services\PdfService;

class ConsolidatedController
{
    private static function filters(Request $request): array
    {
        $f = $request->query;
        $f['page'] = (int) ($f['page'] ?? 1);
        $f['page_size'] = (int) ($f['page_size'] ?? 20);
        // PDF extras are not filters; read via pdf_extras() and kept out of audit filter logs.
        unset($f['serial'], $f['note'], $f['tag'], $f['issued_on']);
        return $f;
    }

    private static function dayWiseSummary(array $rows): array
    {
        $buckets = [];
        foreach ($rows as $row) {
            $key = $row['exam_date'] . '|' . $row['time_slot_label'];
            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'exam_date' => $row['exam_date'], 'weekday' => weekday_of($row['exam_date']),
                    'time_slot_label' => $row['time_slot_label'], 'paper_count' => 0, 'total_students' => 0, 'departments' => [],
                ];
            }
            $buckets[$key]['paper_count']++;
            $buckets[$key]['total_students'] += (int) $row['student_count'];
            $buckets[$key]['departments'][$row['department_name']] = true;
        }
        $out = array_values($buckets);
        foreach ($out as &$b) {
            $b['departments'] = array_keys($b['departments']);
        }
        usort($out, fn ($a, $b) => ($a['exam_date'] . $a['time_slot_label']) <=> ($b['exam_date'] . $b['time_slot_label']));
        return $out;
    }

    public function index(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $filters = self::filters($request);

        $result = EntryService::listEntries($user, $filters);
        $allRows = EntryService::listAllEntriesForExport($user, $filters);

        Response::json($result['rows'], 200, [
            'total' => $result['total'], 'page' => $result['page'], 'page_size' => $result['pageSize'],
            'day_wise_summary' => self::dayWiseSummary($allRows),
        ]);
    }

    public function excel(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $filters = self::filters($request);
        $rows = EntryService::listAllEntriesForExport($user, $filters);
        foreach ($rows as &$r) {
            $r['weekday'] = weekday_of($r['exam_date']);
        }
        unset($r);

        $dayWise = self::dayWiseSummary($rows);
        $byDepartment = [];
        foreach ($rows as $r) {
            $byDepartment[$r['department_name']][] = $r;
        }

        $cycleLabel = $rows ? ($rows[0]['cycle_title'] . ' ' . $rows[0]['cycle_month_year']) : 'All';
        $spreadsheet = ExcelService::buildConsolidatedWorkbook($rows, $dayWise, $byDepartment);
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);

        $safeName = preg_replace('/[^a-z0-9]+/i', '_', $cycleLabel);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="CUJ_Consolidated_Datesheet_' . $safeName . '.xlsx"');
        $writer->save('php://output');

        AuditService::log((int) $user['id'], 'EXPORT_EXCEL', 'consolidated', null, $filters, $request->ip);
        exit;
    }

    public function pdf(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $filters = self::filters($request);
        $rows = EntryService::listAllEntriesForExport($user, $filters);
        if (!$rows) {
            throw new HttpException(404, 'NOT_FOUND', 'No entries match these filters');
        }

        $extras = pdf_extras($user, $request->query);
        $pdfBinary = PdfService::renderOverallPdf([
            'cycleTitle' => $rows[0]['cycle_title'], 'cycleMonthYear' => $rows[0]['cycle_month_year'], 'rows' => $rows,
            'issuedOn' => $extras['issued_on'] ?? date('Y-m-d'), 'serial' => $extras['serial'], 'note' => $extras['note'], 'tag' => $extras['tag'],
        ]);

        AuditService::log((int) $user['id'], 'EXPORT_PDF_OVERALL', 'consolidated', null, $filters + ['serial' => $extras['serial']], $request->ip);

        Response::streamPdf($pdfBinary, 'CUJ_Overall_Datesheet.pdf', false);
    }

    /**
     * Programme x semester tick list: for every programme in the filtered entries, which semesters
     * have papers (regular, or re-appear only). part=odd / part=even keeps alternate rows of the
     * full list (Sr. No. 1, 3, 5... or 2, 4, 6...), each renumbered from 1.
     */
    public function semesterPdf(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $filters = self::filters($request);
        $part = $request->query['part'] ?? null;
        $part = in_array($part, ['odd', 'even'], true) ? $part : null;
        unset($filters['part']);
        $rows = EntryService::listAllEntriesForExport($user, $filters);
        if (!$rows) {
            throw new HttpException(404, 'NOT_FOUND', 'No entries match these filters');
        }

        $programs = [];
        $semSeen = [];
        foreach ($rows as $r) {
            $key = $r['department_name'] . "\x1f" . $r['program_name'];
            $programs[$key] ??= ['department_name' => $r['department_name'], 'program_name' => $r['program_name'], 'sems' => []];
            $sem = (int) $r['semester'];
            $semSeen[$sem] = true;
            if ($r['exam_type'] === 'REGULAR') {
                $programs[$key]['sems'][$sem] = 'Y';
            } elseif (!isset($programs[$key]['sems'][$sem])) {
                $programs[$key]['sems'][$sem] = 'R';
            }
        }
        ksort($programs, SORT_STRING);

        // Columns: odd semesters (1-9) for an odd cycle, even (2-10) for an even one, else every one up to the highest.
        $sems = array_keys($semSeen);
        $max = max($sems);
        $allOdd = !array_filter($sems, fn ($s) => $s % 2 === 0);
        $allEven = !array_filter($sems, fn ($s) => $s % 2 === 1);
        if ($allOdd) {
            $columns = range(1, max(9, $max), 2);
        } elseif ($allEven) {
            $columns = range(2, max(10, $max), 2);
        } else {
            $columns = range(1, $max);
        }

        $list = array_values($programs);
        if ($part !== null) {
            $keep = $part === 'odd' ? 0 : 1;
            $list = array_values(array_filter($list, fn ($i) => $i % 2 === $keep, ARRAY_FILTER_USE_KEY));
        }

        $extras = pdf_extras($user, $request->query);
        $pdfBinary = PdfService::renderSemesterMatrixPdf([
            'cycleTitle' => $rows[0]['cycle_title'], 'cycleMonthYear' => $rows[0]['cycle_month_year'],
            'semesters' => $columns, 'rows' => $list, 'part' => $part,
            'issuedOn' => $extras['issued_on'] ?? date('Y-m-d'), 'serial' => $extras['serial'], 'note' => $extras['note'], 'tag' => $extras['tag'],
        ]);

        AuditService::log((int) $user['id'], 'EXPORT_PDF_SEMESTERS', 'consolidated', null, $filters + ['part' => $part, 'serial' => $extras['serial']], $request->ip);

        $name = 'CUJ_Programme_Semesters' . ($part === 'odd' ? '_List_1' : ($part === 'even' ? '_List_2' : '')) . '.pdf';
        Response::streamPdf($pdfBinary, $name, true);
    }

    public function zip(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $filters = self::filters($request);
        $rows = EntryService::listAllEntriesForExport($user, $filters);
        if (!$rows) {
            throw new HttpException(404, 'NOT_FOUND', 'No entries match these filters');
        }

        $groups = [];
        foreach ($rows as $r) {
            $key = $r['department_id'] . '|' . $r['program_id'] . '|' . $r['semester'] . '|' . $r['exam_type'];
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'departmentName' => $r['department_name'], 'departmentCode' => $r['department_code'],
                    'programId' => $r['program_id'], 'programName' => $r['program_name'], 'programCode' => $r['program_code'],
                    'semester' => $r['semester'], 'examType' => $r['exam_type'],
                    'cycleTitle' => $r['cycle_title'], 'cycleMonthYear' => $r['cycle_month_year'], 'rows' => [],
                ];
            }
            $groups[$key]['rows'][] = $r;
        }

        // One datesheet per department/program/semester, in department order, merged into a single PDF.
        $extras = pdf_extras($user, $request->query);
        $paramsList = [];
        foreach ($groups as $group) {
            $paramsList[] = [
                'issuedOn' => $extras['issued_on'] ?? date('Y-m-d'), 'cycleTitle' => $group['cycleTitle'], 'cycleMonthYear' => $group['cycleMonthYear'],
                'departmentName' => $group['departmentName'], 'programName' => $group['programName'], 'semester' => $group['semester'],
                'examType' => $group['examType'], 'rows' => $group['rows'],
            ];
        }
        $pdfBinary = PdfService::renderCombinedDatesheetPdf($paramsList, $extras);

        AuditService::log((int) $user['id'], 'EXPORT_ALL_PDF', 'consolidated', null, $filters + ['serial' => $extras['serial']], $request->ip);

        Response::streamPdf($pdfBinary, 'CUJ_All_Datesheets.pdf', true);
    }
}

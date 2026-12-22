<?php

declare(strict_types=1);

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Invigilator attendance sheet: one page per centre per session (plus one per re-appear session),
 * the duty chart's columns plus columns filled in by hand in the hall. Shared by the PDF
 * (views/pdf/duty-attendance.php) and the Excel export below.
 */
class DutyAttendanceService
{
    /** "Morning" / "Evening" from the session's start time. */
    public static function sessionName(array $s): string
    {
        return (string) ($s['start_time'] ?? '') !== '' && (string) $s['start_time'] < '12:00' ? 'Morning' : 'Evening';
    }

    /**
     * @return list<array{s:array, centre:string, rooms:list<array{room:string, codes:list<string>, lines:list<array{0:string,1:string,2:string,3:int|string}>, students:int, invigilators:array, required:int}>,
     *              reserves:array, reserve_required:int, deputy:?array, reappear:bool, unroomed:array, students:int}>
     *         in date / session order, regular sessions before the re-appear session of the same time.
     * @param array{date?:?string, slot_id?:?int, centre?:?string} $filter optional: keep only that date / session / centre
     */
    public static function pages(array $overview, array $filter = []): array
    {
        $pages = [];
        foreach ($overview['slots'] as $s) {
            $when = $s['exam_date'] . ' ' . $s['start_time'] . ' 0';
            if ($s['has_seating']) {
                foreach ($s['centres'] as $ci => $c) {
                    $rooms = [];
                    foreach ($s['rooms'] as $r) {
                        if ($r['centre'] === $c['centre']) {
                            $rooms[] = ['room' => $r['room'], 'floor' => (string) ($r['floor'] ?? ''), 'codes' => array_column($r['courses'], 'code'), 'lines' => DutyService::courseLines($r['courses'], $r['programs'] ?? []),
                                'students' => (int) $r['students'],
                                'invigilators' => $r['invigilators'], 'required' => (int) $r['required']];
                        }
                    }
                    usort($rooms, fn ($a, $b) => strnatcasecmp($a['room'], $b['room']));
                    $pages[] = ['when' => $when, 's' => $s, 'centre' => (string) $c['centre'], 'rooms' => $rooms,
                        'reserves' => $c['reserves'], 'reserve_required' => (int) $c['reserve_required'], 'deputy' => $c['deputy'],
                        'reappear' => false, 'unroomed' => $ci === 0 ? $s['unroomed'] : []];
                }
            } else {
                $pages[] = ['when' => $when, 's' => $s, 'centre' => '', 'rooms' => [['room' => '', 'codes' => [], 'lines' => [], 'students' => (int) $s['total_students'],
                    'invigilators' => $s['invigilators'], 'required' => (int) $s['required']]],
                    'reserves' => $s['reserves'], 'reserve_required' => (int) $s['reserve_required'], 'deputy' => null, 'reappear' => false, 'unroomed' => []];
            }
        }
        foreach ($overview['reappear'] ?? [] as $rs) {
            $pages[] = ['when' => $rs['exam_date'] . ' ' . $rs['start_time'] . ' 1', 's' => $rs, 'centre' => (string) ($rs['centre'] ?? DutyService::REAPPEAR_PLACE),
                'rooms' => [['room' => '', 'codes' => array_column($rs['courses'], 'code'), 'lines' => self::reappearLines($rs['papers'] ?? []),
                    'students' => (int) $rs['total_students'],
                    'invigilators' => $rs['invigilators'], 'required' => max(1, count($rs['invigilators']))]],
                'reserves' => [], 'reserve_required' => 0, 'deputy' => $rs['deputy'] ?? null, 'reappear' => true, 'unroomed' => []];
        }
        $pages = array_values(array_filter($pages, fn ($p) =>
            (empty($filter['date']) || $p['s']['exam_date'] === $filter['date'])
            && (empty($filter['slot_id']) || (int) $p['s']['time_slot_id'] === (int) $filter['slot_id'])
            && (!isset($filter['centre']) || $filter['centre'] === null || mb_strtolower(self::centreLabel($p)) === mb_strtolower($filter['centre']))));
        usort($pages, fn ($a, $b) => $a['when'] <=> $b['when']);
        foreach ($pages as &$p) {
            $p['students'] = array_sum(array_column($p['rooms'], 'students'));
        }
        unset($p);
        return $pages;
    }

    /**
     * Counts per centre per session for the Superintendent / Deputy summary, from the attendance pages:
     * rooms, papers, students, invigilators posted / needed, reserves posted / needed.
     * @return list<array{date:string, weekday:string, session:string, label:string, centre:string, deputy:?string, reappear:bool,
     *              rooms:int, papers:int, students:int, inv:int, inv_need:int, res:int, res_need:int}>
     */
    public static function centreSummary(array $overview, array $filter = []): array
    {
        $out = [];
        foreach (self::pages($overview, $filter) as $p) {
            $s = $p['s'];
            $codes = [];
            $inv = count($p['unroomed']);
            $need = 0;
            $rooms = 0;
            foreach ($p['rooms'] as $r) {
                $rooms += $r['room'] !== '' ? 1 : 0;
                $codes = array_merge($codes, $r['codes']);
                $inv += count($r['invigilators']);
                $need += (int) $r['required'];
            }
            $out[] = ['date' => $s['exam_date'], 'weekday' => (string) ($s['weekday'] ?? weekday_of($s['exam_date'])),
                'session' => self::sessionName($s), 'label' => (string) $s['time_slot_label'], 'centre' => self::centreLabel($p),
                'deputy' => $p['deputy']['name'] ?? null, 'reappear' => $p['reappear'],
                'rooms' => $rooms, 'papers' => count(array_unique($codes)), 'students' => (int) $p['students'],
                'inv' => $inv, 'inv_need' => $need, 'res' => count($p['reserves']), 'res_need' => (int) $p['reserve_required']];
        }
        return $out;
    }

    /** The centre a page is for, as shown in the filter: "All rooms" for a session without seating. */
    public static function centreLabel(array $page): string
    {
        return $page['centre'] !== '' ? $page['centre'] : 'All rooms';
    }

    /** Course lines for a re-appear session, from its papers (each already one programme + semester). */
    private static function reappearLines(array $papers): array
    {
        return DutyService::courseLines(array_map(fn ($p) => ['code' => $p['course_code'], 'name' => $p['course_name'],
            'groups' => [['program' => (string) $p['program'], 'semester' => $p['semester'] !== null ? (int) $p['semester'] : null,
                'students' => isset($p['students']) ? (int) $p['students'] : '']]], $papers));
    }

    /**
     * One sheet, one row per invigilator; room figures are merged over the room's rows. Each
     * centre / session block starts on a new printed page with the column headings repeated.
     */
    public static function workbook(array $overview, array $filter = []): Spreadsheet
    {
        $wb = new Spreadsheet();
        $wb->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $cycle = $overview['cycle'];
        $wb->getProperties()->setTitle('Invigilator Attendance - ' . $cycle['title'] . ' ' . $cycle['month_year']);
        $sheet = $wb->getActiveSheet();
        $sheet->setTitle('Attendance');

        $headers = ['Date', 'Day', 'Session', 'Centre', 'S.No', 'Room / Class', 'Course Code', 'Course Name', 'Programme', 'Sem', 'Students Allotted', 'Present', 'Absent',
            'Invigilator', 'Employee Code', 'Dept', 'Arrival Time', 'Signature', 'Copies Issued', 'Suppl. Sheets', 'Unused Copies Returned',
            'UFM Cases', 'Signature on Relieving', 'Remarks'];
        $widths = [11, 10, 9, 13, 5, 18, 13, 28, 32, 5, 9, 8, 8, 24, 13, 8, 9, 16, 9, 9, 10, 7, 16, 16];
        foreach ($headers as $i => $h) {
            $sheet->setCellValue([$i + 1, 1], $h);
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($widths[$i]);
        }
        $sheet->getStyle('A1:X1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FF000000']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFDCE5F5']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        // Hand-filled columns in an even lighter blue.
        foreach (['L1:M1', 'Q1:X1'] as $range) {
            $sheet->getStyle($range)->getFill()->getStartColor()->setARGB('FFEEF2FA');
        }
        $sheet->getRowDimension(1)->setRowHeight(32);
        $sheet->freezePane('A2');

        $r = 2;
        $roomCols = ['E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'S', 'T', 'U', 'V', 'X']; // merged over a room's invigilator rows
        foreach (self::pages($overview, $filter) as $pi => $pg) {
            $s = $pg['s'];
            $base = [ddmmyyyy($s['exam_date']), $s['weekday'], self::sessionName($s), $pg['centre'] !== '' ? $pg['centre'] : 'All rooms'];
            $first = $r;
            $sn = 0;
            $rows = [];
            foreach ($pg['rooms'] as $room) {
                $sn++;
                $lines = max(count($room['invigilators']), $room['required'], 1);
                for ($i = 0; $i < $lines; $i++) {
                    $rows[] = ['sn' => $sn, 'room' => $room, 'a' => $room['invigilators'][$i] ?? null, 'first' => $i === 0, 'lines' => $lines, 'kind' => 'room'];
                }
            }
            foreach ($pg['unroomed'] as $a) {
                $rows[] = ['sn' => ++$sn, 'room' => ['room' => 'Room not fixed', 'codes' => [], 'lines' => [], 'students' => ''], 'a' => $a, 'first' => true, 'lines' => 1, 'kind' => 'room'];
            }
            $reserveLines = max(count($pg['reserves']), $pg['reserve_required']);
            for ($i = 0; $i < $reserveLines; $i++) {
                $rows[] = ['sn' => $i + 1, 'room' => ['room' => 'Reserve', 'codes' => [], 'lines' => [], 'students' => ''], 'a' => $pg['reserves'][$i] ?? null,
                    'first' => true, 'lines' => 1, 'kind' => 'reserve'];
            }

            foreach ($rows as $row) {
                $a = $row['a'];
                $room = $row['room'];
                $lines = $row['first'] ? ($room['lines'] ?? []) : [];
                $sheet->fromArray(array_merge($base, [
                    $row['first'] ? $row['sn'] : '', $row['first'] ? DutyService::roomWithFloor((string) $room['room'], $room['floor'] ?? null, "\n") : '',
                    '', implode("\n", array_column($lines, 1)), implode("\n", array_map(fn ($l) => $l[2] . (($l[4] ?? '') !== '' ? ' (' . $l[4] . ')' : ''), $lines)), implode("\n", array_column($lines, 3)),
                    $row['first'] ? $room['students'] : '', '', '',
                    $a ? $a['name'] : 'NOT ASSIGNED', '', $a['department_code'] ?? '', '', '', '', '', '', '', '', '',
                ]), null, "A{$r}", true);
                $sheet->getCell("O{$r}")->setValueExplicit((string) ($a['employee_code'] ?? ''), DataType::TYPE_STRING);
                $sheet->getCell("G{$r}")->setValueExplicit(implode("\n", array_column($lines, 0)), DataType::TYPE_STRING);
                $sheet->getCell("F{$r}")->setValueExplicit($row['first'] ? DutyService::roomWithFloor((string) $room['room'], $room['floor'] ?? null, "\n") : '', DataType::TYPE_STRING);
                if (!$a) {
                    $sheet->getStyle("N{$r}")->getFont()->setBold(true)->getColor()->setARGB('FFB91C1C');
                }
                if ($row['kind'] === 'reserve') {
                    $sheet->getStyle("E{$r}:X{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFF7E6');
                    $sheet->getStyle("F{$r}")->getFont()->setBold(true);
                }
                if ($row['first'] && $row['lines'] > 1) {
                    $last = $r + $row['lines'] - 1;
                    foreach ($roomCols as $col) {
                        $sheet->mergeCells("{$col}{$r}:{$col}{$last}");
                    }
                }
                // Course lines sit in cells merged over the room's invigilator rows: about two text lines each.
                $sheet->getRowDimension($r)->setRowHeight(max(30, (int) ceil(count($room['lines'] ?? []) * 26 / $row['lines'])));
                $r++;
            }
            // Total row for the block.
            $sheet->fromArray(array_merge($base, ['', 'Total', '', '', '', '', $pg['students']]), null, "A{$r}", true);
            $sheet->getStyle("A{$r}:X{$r}")->getFont()->setBold(true);
            $sheet->getStyle("E{$r}:X{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');
            $sheet->getRowDimension($r)->setRowHeight(22);
            if ($pi % 2 === 1) {
                $sheet->getStyle("A{$first}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFEFF4FF');
            }
            $sheet->setBreak("A{$r}", Worksheet::BREAK_ROW); // next centre / session on a new printed page
            $r++;
        }

        $lastRow = max(1, $r - 1);
        $sheet->getStyle("A1:X{$lastRow}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF6B7280']]],
        ]);
        if ($lastRow > 1) {
            $sheet->getStyle("A2:X{$lastRow}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
            $sheet->getStyle("E2:E{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("J2:M{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("S2:V{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->setAutoFilter("A1:X{$lastRow}");
        }
        $setup = $sheet->getPageSetup();
        $setup->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $setup->setPaperSize(PageSetup::PAPERSIZE_A4);
        $setup->setFitToWidth(1);
        $setup->setFitToHeight(0);
        $setup->setRowsToRepeatAtTopByStartAndEnd(1, 1);
        $sheet->getPageMargins()->setLeft(0.25)->setRight(0.25)->setTop(0.4)->setBottom(0.4);
        $sheet->getHeaderFooter()->setOddFooter('&CInvigilator Attendance Sheet - ' . str_replace('&', '&&', $cycle['title'] . ' ' . $cycle['month_year']) . ' - Page &P of &N');
        return $wb;
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Excel export of a duty roster, one plain row per item and sorted, so it can be read, filtered
 * and printed directly:
 *   1. Summary         one row per session (needed / assigned / short)
 *   2. Room-wise Chart one block per room (a line per course / programme / semester, Invigilator 1, 2, ...)
 *                      plus a Reserves row per centre
 *   3. Re-appear       one row per re-appear paper, with the session's hand-assigned invigilators
 *   4. Duty Roster     one row per duty (regular and re-appear), with contact details
 *   5. Staff Summary   one row per staff member, by designation then name
 *   6. Superintendents Superintendent and the Deputy Superintendent of each centre
 */
class DutyExportService
{
    private const BAND = 'FFEFF4FF';       // every other session
    private const RESERVE_FILL = 'FFFFF7E6';
    private const SHORT_COLOR = 'FFB91C1C';
    private const DESIGNATION_ORDER = ['Professor' => 0, 'Associate Professor' => 1, 'Assistant Professor' => 2];

    private static function header(Worksheet $sheet, array $headers, array $widths): void
    {
        foreach ($headers as $i => $h) {
            $sheet->setCellValue([$i + 1, 1], $h);
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($widths[$i] ?? 16);
        }
        $last = $sheet->getHighestColumn();
        $sheet->getStyle("A1:{$last}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1E3A8A']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->freezePane('A2');
    }

    private static function finish(Worksheet $sheet, bool $landscape = true): void
    {
        $lastCol = $sheet->getHighestColumn();
        $lastRow = $sheet->getHighestRow();
        $range = "A1:{$lastCol}{$lastRow}";
        $sheet->getStyle($range)->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FFB8C2D6']]],
            'alignment' => ['vertical' => Alignment::VERTICAL_TOP],
        ]);
        if ($lastRow > 1) {
            $sheet->getStyle("A2:{$lastCol}{$lastRow}")->getAlignment()->setWrapText(true);
            $sheet->setAutoFilter($range);
        }
        $setup = $sheet->getPageSetup();
        $setup->setOrientation($landscape ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT);
        $setup->setPaperSize(PageSetup::PAPERSIZE_A4);
        $setup->setFitToWidth(1);
        $setup->setFitToHeight(0);
        $setup->setRowsToRepeatAtTopByStartAndEnd(1, 1);
        $sheet->getPageMargins()->setLeft(0.3)->setRight(0.3)->setTop(0.4)->setBottom(0.4);
    }

    private static function fill(Worksheet $sheet, string $range, string $argb): void
    {
        $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($argb);
    }

    private static function text(Worksheet $sheet, string $cell, ?string $value): void
    {
        $sheet->getCell($cell)->setValueExplicit((string) $value, DataType::TYPE_STRING);
    }

    /** "Morning" / "Evening" from the start time, for a short sortable session column. */
    private static function session(array $s): string
    {
        return isset($s['start_time']) && (string) $s['start_time'] !== '' && (string) $s['start_time'] < '12:00' ? 'Morning' : 'Evening';
    }

    /** Name with department code, short enough for a chart cell. */
    private static function person(array $a): string
    {
        return $a['name'] . (!empty($a['department_code']) ? ' (' . $a['department_code'] . ')' : '');
    }

    private static function designationRank(?string $designation): int
    {
        return self::DESIGNATION_ORDER[DutyService::capDesignation($designation) ?? ''] ?? 3;
    }

    public static function workbook(array $overview): Spreadsheet
    {
        $wb = new Spreadsheet();
        $wb->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $cycle = $overview['cycle'];
        $wb->getProperties()->setTitle('Invigilation Duties - ' . $cycle['title'] . ' ' . $cycle['month_year']);
        $slots = $overview['slots'];

        self::summarySheet($wb->getActiveSheet(), $slots);
        self::chartSheet($wb->createSheet(), $slots);
        $reappear = $overview['reappear'] ?? [];
        if ($reappear) {
            self::reappearSheet($wb->createSheet(), $reappear);
        }
        self::rosterSheet($wb->createSheet(), $slots, $reappear);
        self::staffSheet($wb->createSheet(), $overview['staff_load']);
        self::superintendentSheet($wb->createSheet(), $overview);

        $wb->setActiveSheetIndex(0);
        return $wb;
    }

    // 1. One row per session.
    private static function summarySheet(Worksheet $sheet, array $slots): void
    {
        $sheet->setTitle('Summary');
        self::header($sheet, ['Date', 'Day', 'Session', 'Time', 'Papers', 'Students', 'Rooms', 'Invigilators Needed', 'Invigilators Assigned',
            'Reserves Needed', 'Reserves Assigned', 'Short'], [12, 11, 10, 17, 8, 10, 8, 13, 13, 11, 11, 8]);
        $r = 2;
        $sum = array_fill(0, 8, 0);
        foreach ($slots as $s) {
            $row = [$s['paper_count'], $s['total_students'], $s['has_seating'] ? count($s['rooms']) : 0, $s['required'],
                count($s['invigilators']), $s['reserve_required'], count($s['reserves']), $s['shortfall'] + $s['reserve_shortfall']];
            $sheet->fromArray(array_merge([ddmmyyyy($s['exam_date']), $s['weekday'], self::session($s), $s['time_slot_label']], $row), null, "A{$r}", true);
            if (!$s['has_seating']) {
                $sheet->setCellValue("G{$r}", 'No seating');
            }
            if ($row[7] > 0) {
                $sheet->getStyle("L{$r}")->getFont()->setBold(true)->getColor()->setARGB(self::SHORT_COLOR);
            }
            foreach ($row as $i => $v) {
                $sum[$i] += $v;
            }
            $r++;
        }
        $sheet->fromArray(array_merge(['Total', '', count($slots) . ' sessions', ''], $sum), null, "A{$r}", true);
        $sheet->getStyle("A{$r}:L{$r}")->getFont()->setBold(true);
        self::fill($sheet, "A{$r}:L{$r}", 'FFE2E8F0');
        $sheet->getStyle("E2:L{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        self::finish($sheet);
        $sheet->setAutoFilter('A1:L' . max(1, $r - 1));
    }

    // 2. One block per room (and a Reserves row per centre), sorted by date, session, centre, room. A room block has
    //    one line per course + programme + semester seated in it, ordered by semester; the room's own cells (room,
    //    students, invigilators, remarks) are merged over its lines and a heavier rule closes each block.
    private static function chartSheet(Worksheet $sheet, array $slots): void
    {
        $sheet->setTitle('Room-wise Chart');
        $rows = [];
        $cols = 2;
        foreach ($slots as $si => $s) {
            $base = [ddmmyyyy($s['exam_date']), $s['weekday'], self::session($s)];
            if (!$s['has_seating']) {
                $rows[] = ['band' => $si, 'reserve' => false, 'cells' => array_merge($base, ['', 'No seating uploaded', $s['total_students']]), 'lines' => [],
                    'people' => [implode('; ', array_map([self::class, 'person'], $s['invigilators']))], 'short' => $s['shortfall']];
                $rows[] = ['band' => $si, 'reserve' => true, 'cells' => array_merge($base, ['', 'Reserves', '']), 'lines' => [],
                    'people' => array_map([self::class, 'person'], $s['reserves']), 'short' => $s['reserve_shortfall']];
                $cols = max($cols, count($s['reserves']));
                continue;
            }
            $centreOrder = array_flip(array_map(fn ($c) => (string) $c['centre'], $s['centres']));
            $rooms = $s['rooms'];
            usort($rooms, fn ($a, $b) => [$centreOrder[(string) $a['centre']] ?? 99, 0] <=> [$centreOrder[(string) $b['centre']] ?? 99, 0]
                ?: strnatcasecmp($a['room'], $b['room']));
            $byCentre = [];
            foreach ($rooms as $room) {
                $byCentre[(string) $room['centre']][] = $room;
            }
            foreach ($s['centres'] as $c) {
                foreach ($byCentre[(string) $c['centre']] ?? [] as $room) {
                    $people = array_map([self::class, 'person'], $room['invigilators']);
                    $cols = max($cols, count($people), $room['required']);
                    $rows[] = ['band' => $si, 'reserve' => false, 'cells' => array_merge($base, [(string) $c['centre'], DutyService::roomWithFloor((string) $room['room'], $room['floor'] ?? null, "\n"), $room['students']]),
                        'lines' => array_map(fn ($l) => [$l[0], $l[1], $l[2] . ($l[4] !== '' ? ' (' . $l[4] . ')' : ''), $l[3]],
                            DutyService::courseLines($room['courses'], $room['programs'] ?? [])), 'people' => $people, 'short' => $room['shortfall']];
                }
                $people = array_map([self::class, 'person'], $c['reserves']);
                $cols = max($cols, count($people));
                $rows[] = ['band' => $si, 'reserve' => true, 'cells' => array_merge($base, [(string) $c['centre'], 'Reserves', '']), 'lines' => [],
                    'people' => $people, 'short' => $c['reserve_shortfall']];
            }
            if ($s['unroomed']) {
                $rows[] = ['band' => $si, 'reserve' => false, 'cells' => array_merge($base, ['', 'Not posted to a room', '']), 'lines' => [],
                    'people' => [implode('; ', array_map([self::class, 'person'], $s['unroomed']))], 'short' => 0];
            }
        }

        $headers = ['Date', 'Day', 'Session', 'Centre', 'Room', 'Students', 'Course Code', 'Course Name', 'Programme', 'Sem'];
        $widths = [12, 11, 10, 12, 24, 9, 14, 36, 44, 6];
        $firstPerson = count($headers) + 1;
        for ($i = 1; $i <= $cols; $i++) {
            $headers[] = 'Invigilator ' . $i;
            $widths[] = 26;
        }
        $headers[] = 'Remarks';
        $widths[] = 12;
        self::header($sheet, $headers, $widths);
        $lastIdx = count($headers);
        $lastCol = Coordinate::stringFromColumnIndex($lastIdx);

        $r = 2;
        $blockEnds = [];
        foreach ($rows as $row) {
            $lines = $row['lines'] ?: [['', '', '', '']];
            $tail = array_merge(array_pad($row['people'], $cols, ''), [$row['short'] > 0 ? $row['short'] . ' short' : '']);
            $start = $r;
            foreach ($lines as $i => $line) {
                $sheet->fromArray(array_merge($i === 0 ? $row['cells'] : array_fill(0, 6, null), $line, $i === 0 ? $tail : []), null, "A{$r}", true);
                self::text($sheet, "G{$r}", $line[0]);
                $r++;
            }
            $end = $r - 1;
            self::text($sheet, "E{$start}", $row['cells'][4]);
            if ($end > $start) {
                foreach (array_merge(range(1, 6), range($firstPerson, $lastIdx)) as $ci) {
                    $col = Coordinate::stringFromColumnIndex($ci);
                    $sheet->mergeCells("{$col}{$start}:{$col}{$end}");
                }
            }
            if ($row['band'] % 2 === 1) {
                self::fill($sheet, "A{$start}:{$lastCol}{$end}", self::BAND);
            }
            if ($row['reserve']) {
                self::fill($sheet, "D{$start}:{$lastCol}{$end}", self::RESERVE_FILL);
                $sheet->getStyle("E{$start}")->getFont()->setBold(true);
            }
            if ($row['short'] > 0) {
                $sheet->getStyle("{$lastCol}{$start}")->getFont()->setBold(true)->getColor()->setARGB(self::SHORT_COLOR);
            }
            $blockEnds[] = $end;
        }
        $last = max(2, $r - 1);
        $sheet->getStyle("F2:F{$last}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("J2:J{$last}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        self::finish($sheet);
        $sheet->getStyle("A2:{$lastCol}{$last}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        foreach ($blockEnds as $e) {
            $sheet->getStyle("A{$e}:{$lastCol}{$e}")->getBorders()->getBottom()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setARGB('FF64748B');
        }
    }

    // 3. Re-appear papers, one row each, sorted by date and session; invigilators on the session's first row.
    private static function reappearSheet(Worksheet $sheet, array $reappear): void
    {
        $sheet->setTitle('Re-appear');
        $cols = 2;
        foreach ($reappear as $rs) {
            $cols = max($cols, count($rs['invigilators']));
        }
        $headers = ['Date', 'Day', 'Session', 'Course Code', 'Course Name', 'Programme', 'Sem', 'Dept', 'Students', 'Session Students'];
        $widths = [12, 11, 10, 14, 34, 34, 6, 8, 9, 10];
        for ($i = 1; $i <= $cols; $i++) {
            $headers[] = 'Invigilator ' . $i;
            $widths[] = 26;
        }
        self::header($sheet, $headers, $widths);
        $lastCol = $sheet->getHighestColumn();
        $r = 2;
        foreach ($reappear as $si => $rs) {
            $first = $r;
            foreach ($rs['papers'] as $pi => $p) {
                $people = $pi === 0 ? array_map([self::class, 'person'], $rs['invigilators']) : [];
                $missing = $pi === 0 && !$people;
                if ($missing) {
                    $people = ['NOT ASSIGNED'];
                }
                $sheet->fromArray(array_merge([ddmmyyyy($rs['exam_date']), $rs['weekday'], self::session($rs), '', $p['course_name'], $p['program'],
                    $p['semester'], $p['department_code'], $p['students'], $pi === 0 ? $rs['total_students'] : ''], array_pad($people, $cols, '')), null, "A{$r}", true);
                self::text($sheet, "D{$r}", $p['course_code']);
                if ($missing) {
                    $sheet->getStyle("K{$r}")->getFont()->setBold(true)->getColor()->setARGB(self::SHORT_COLOR);
                }
                $r++;
            }
            if ($si % 2 === 1 && $r > $first) {
                self::fill($sheet, "A{$first}:{$lastCol}" . ($r - 1), self::BAND);
            }
        }
        $sheet->getStyle('G2:J' . max(2, $r - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        self::finish($sheet);
    }

    // 4. One row per duty: date, session, regular before re-appear, centre, invigilators before reserves, room, name.
    private static function rosterSheet(Worksheet $sheet, array $slots, array $reappear = []): void
    {
        $sheet->setTitle('Duty Roster');
        self::header($sheet, ['S.No', 'Date', 'Day', 'Session', 'Centre', 'Room', 'Duty', 'Employee Code', 'Name', 'Designation', 'Department', 'Phone', 'Email'],
            [6, 12, 11, 10, 12, 24, 11, 14, 26, 20, 40, 13, 30]);
        $list = [];
        foreach ($slots as $s) {
            $roomCentre = array_column($s['rooms'], 'centre', 'id');
            foreach (array_merge($s['invigilators'], $s['reserves']) as $a) {
                $reserve = $a['role'] === 'RESERVE';
                $centre = $reserve ? (string) ($a['centre'] ?? '') : (string) ($a['room_id'] !== null ? ($roomCentre[$a['room_id']] ?? '') : '');
                $list[] = ['when' => $s['exam_date'] . ' ' . $s['start_time'], 'kind' => 0, 's' => $s, 'a' => $a, 'centre' => $centre, 'reserve' => $reserve,
                    'room' => $reserve ? 'Reserve' : DutyService::roomWithFloor((string) ($a['room_name'] ?? ''), $a['room_floor'] ?? null), 'duty' => $reserve ? 'Reserve' : 'Invigilator'];
            }
        }
        foreach ($reappear as $s) {
            foreach ($s['invigilators'] as $a) {
                $list[] = ['when' => $s['exam_date'] . ' ' . $s['start_time'], 'kind' => 1, 's' => $s, 'a' => $a, 'centre' => (string) ($s['centre'] ?? 'Re-appear'), 'reserve' => false,
                    'room' => DutyService::REAPPEAR_PLACE, 'duty' => 'Invigilator (Re-appear)'];
            }
        }
        usort($list, fn ($x, $y) => [$x['when'], $x['kind'], $x['centre'], $x['reserve']] <=> [$y['when'], $y['kind'], $y['centre'], $y['reserve']]
            ?: strnatcasecmp($x['room'], $y['room']) ?: strcasecmp($x['a']['name'], $y['a']['name']));
        // Shade every other session.
        $band = -1;
        $prev = null;
        foreach ($list as &$d) {
            if ($d['when'] !== $prev) {
                $band++;
                $prev = $d['when'];
            }
            $d['si'] = $band;
        }
        unset($d);

        $r = 2;
        foreach ($list as $i => $d) {
            $s = $d['s'];
            $a = $d['a'];
            $sheet->fromArray([$i + 1, ddmmyyyy($s['exam_date']), $s['weekday'], self::session($s), $d['centre'], $d['room'],
                $d['duty'], '', $a['name'], $a['designation'] ?? '', $a['department_name'] ?? '', '', $a['email'] ?? ''],
                null, "A{$r}", true);
            self::text($sheet, "F{$r}", $d['room']);
            self::text($sheet, "H{$r}", $a['employee_code']);
            self::text($sheet, "L{$r}", (string) ($a['phone'] ?? ''));
            if ($d['si'] % 2 === 1) {
                self::fill($sheet, "A{$r}:M{$r}", self::BAND);
            }
            if ($d['reserve']) {
                self::fill($sheet, "F{$r}:G{$r}", self::RESERVE_FILL);
            }
            $r++;
        }
        self::finish($sheet);
    }

    // 5. One row per staff member: Professors, Associate, Assistant, others; then by name.
    private static function staffSheet(Worksheet $sheet, array $load): void
    {
        $sheet->setTitle('Staff Summary');
        self::header($sheet, ['S.No', 'Employee Code', 'Name', 'Designation', 'Department', 'Whole-exam Role', 'Invigilation', 'Reserve', 'Total', 'Duties'],
            [6, 14, 26, 20, 38, 22, 11, 9, 8, 50]);
        usort($load, fn ($a, $b) => self::designationRank($a['designation']) <=> self::designationRank($b['designation'])
            ?: strcasecmp($a['name'], $b['name']));
        $r = 2;
        foreach ($load as $i => $l) {
            $duties = array_map(fn ($d) => ddmmyyyy($d['exam_date']) . ' ' . self::session($d) . ' - '
                . ($d['role'] === 'RESERVE' ? 'Reserve' . (!empty($d['centre']) ? ', ' . $d['centre'] : '') : ($d['room'] ?: 'Invigilator')), $l['duties']);
            $role = $l['is_superintendent'] ? 'Superintendent' : ($l['deputy_centre'] !== null ? 'Deputy Supdt. (' . $l['deputy_centre'] . ')' : '');
            $sheet->fromArray([$i + 1, '', $l['name'], $l['designation'] ?? '', $l['department_name'] ?? '', $role,
                $l['invigilator'], $l['reserve'], $l['total'], implode("\n", $duties)], null, "A{$r}", true);
            self::text($sheet, "B{$r}", $l['employee_code']);
            if ($role !== '') {
                self::fill($sheet, "F{$r}", 'FFE0F2FE');
            }
            $r++;
        }
        $sheet->getStyle('G2:I' . max(2, $r - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        self::finish($sheet);
    }

    // 6. Superintendent and Deputy Superintendents (whole examination).
    private static function superintendentSheet(Worksheet $sheet, array $overview): void
    {
        $sheet->setTitle('Superintendents');
        self::header($sheet, ['Role', 'Centre', 'Days', 'Sessions', 'From', 'To', 'Employee Code', 'Name', 'Designation', 'Department', 'Phone', 'Email'],
            [22, 14, 7, 9, 12, 12, 14, 26, 20, 38, 13, 30]);
        $sup = $overview['superintendent'] ?? null;
        $dates = array_column($overview['slots'], 'exam_date');
        $rows = [['Superintendent', 'All centres', count(array_unique($dates)), count($overview['slots']),
            $dates ? ddmmyyyy(min($dates)) : '', $dates ? ddmmyyyy(max($dates)) : '', $sup]];
        $centres = array_values(array_filter($overview['centre_deputies'] ?? [], fn ($c) => $c['in_use'] || $c['deputy'] !== null));
        usort($centres, fn ($a, $b) => strnatcasecmp($a['centre'], $b['centre']));
        foreach ($centres as $c) {
            $rows[] = ['Deputy Superintendent', $c['centre'], $c['days'], $c['sessions'],
                $c['first_date'] ? ddmmyyyy($c['first_date']) : '', $c['last_date'] ? ddmmyyyy($c['last_date']) : '', $c['deputy']];
        }
        $r = 2;
        foreach ($rows as [$role, $centre, $days, $sessions, $from, $to, $p]) {
            $sheet->fromArray([$role, $centre, $days, $sessions, $from, $to, '', $p['name'] ?? 'NOT ASSIGNED',
                $p['designation'] ?? '', $p['department_name'] ?? '', '', $p['email'] ?? ''], null, "A{$r}", true);
            self::text($sheet, "G{$r}", (string) ($p['employee_code'] ?? ''));
            self::text($sheet, "K{$r}", (string) ($p['phone'] ?? ''));
            if ($p === null) {
                $sheet->getStyle("H{$r}")->getFont()->setBold(true)->getColor()->setARGB(self::SHORT_COLOR);
            }
            $r++;
        }
        self::finish($sheet);
    }
}

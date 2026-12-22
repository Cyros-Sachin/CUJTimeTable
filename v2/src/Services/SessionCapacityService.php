<?php

declare(strict_types=1);

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

/**
 * Seating capacity sheet per exam session, in the layout of the Exam Branch's "Seating Capacity"
 * workbook: one sheet per date + session with S.No, Building, Floor, Room / Qtr, Desk Capacity
 * ("32 * 2 = 64"), Seating Capacity, Students and "Alloted to" (one column per programme in the
 * room), plus a Summary sheet. Built from the saved seating and Admin > Rooms & Capacity.
 */
class SessionCapacityService
{
    /** "16 * 2 + 12 * 3 = 68" from the room's desk rows (desks grouped by seats per desk). */
    public static function deskCapacity(?array $room): string
    {
        if ($room === null) {
            return '';
        }
        $bySeats = [];
        foreach (RoomService::seatRows($room) as [$desks, $seats]) {
            $bySeats[$seats] = ($bySeats[$seats] ?? 0) + $desks;
        }
        krsort($bySeats);
        $parts = [];
        $total = 0;
        foreach ($bySeats as $seats => $desks) {
            $parts[] = $desks . ' * ' . $seats;
            $total += $desks * $seats;
        }
        return implode(' + ', $parts) . ' = ' . $total;
    }

    /** "30 M.Sc. Botany (Sem 1)" for each programme in the room; codes only when the seating has no programmes. */
    public static function allotted(array $room): array
    {
        $out = [];
        foreach (SeatPlanService::roomGroups($room) as $g) {
            $out[] = $g['program'] !== ''
                ? $g['students'] . ' ' . $g['program'] . ($g['semester'] ? ' (Sem ' . $g['semester'] . ')' : '')
                : $g['students'] . ' ' . implode(' / ', $g['codes']);
        }
        return $out;
    }

    /** @param array{date?:?string, slot_id?:?int, centre?:?string} $filter */
    public static function workbook(array $overview, array $rooms, array $filter = []): Spreadsheet
    {
        $master = [];
        foreach ($rooms as $r) {
            $master[mb_strtolower($r['label'])] = $r;
        }
        $cycle = $overview['cycle'];
        $wb = new Spreadsheet();
        $summary = $wb->getActiveSheet();
        $summary->setTitle('Summary');
        $summary->setCellValue('A1', 'Seating capacity by session · ' . $cycle['title'] . ' - ' . $cycle['month_year']);
        $summary->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $summary->fromArray(['Date', 'Day', 'Session', 'Time', 'Rooms', 'Seating Capacity', 'Students Seated', 'Vacant Seats', 'Registered'], null, 'A3');
        self::head($summary, 'A3:I3');
        foreach ([12, 12, 10, 20, 8, 16, 16, 13, 12] as $i => $w) {
            $summary->getColumnDimensionByColumn($i + 1)->setWidth($w);
        }
        $sr = 4;
        $usedNames = [];
        foreach ($overview['slots'] as $s) {
            if (!empty($filter['date']) && $s['exam_date'] !== $filter['date']) {
                continue;
            }
            if (!empty($filter['slot_id']) && (int) $s['time_slot_id'] !== (int) $filter['slot_id']) {
                continue;
            }
            $session = DutyAttendanceService::sessionName($s);
            $roomsHere = array_values(array_filter($s['rooms'] ?? [], fn ($r) => empty($filter['centre']) || mb_strtolower((string) $r['centre']) === mb_strtolower($filter['centre'])));
            usort($roomsHere, fn ($a, $b) => [mb_strtolower((string) $a['centre']), (string) ($a['floor'] ?? '')] <=> [mb_strtolower((string) $b['centre']), (string) ($b['floor'] ?? '')] ?: strnatcasecmp($a['room'], $b['room']));

            // Sheet name: "01.12 Morning" (Excel: at most 31 characters, unique).
            $name = date('d.m.Y', strtotime($s['exam_date'])) . ' ' . $session;
            $base = $name;
            for ($i = 2; isset($usedNames[mb_strtolower($name)]); $i++) {
                $name = mb_substr($base, 0, 27) . ' (' . $i . ')';
            }
            $usedNames[mb_strtolower($name)] = true;
            $sh = $wb->createSheet();
            $sh->setTitle(trim($name));
            $sh->setCellValue('A1', 'Seating Plan for ' . $cycle['title'] . ' (' . $cycle['month_year'] . ') · ' . ddmmyyyy($s['exam_date']) . ' (' . $s['weekday'] . ') · ' . $session . ' · ' . $s['time_slot_label']);
            $sh->getStyle('A1')->getFont()->setBold(true)->setSize(12);
            $maxAllot = max(1, ...array_map(fn ($r) => count(self::allotted($r)), $roomsHere ?: [['programs' => [], 'students' => 0, 'courses' => []]]));
            $headers = ['S.no.', 'Building', 'Floor', 'Room / Qtr', 'Desk Capacity', 'Seating Capacity', 'Students', 'Alloted to'];
            $sh->fromArray($headers, null, 'A2');
            $lastCol = 7 + $maxAllot + 1;   // + Papers
            $sh->setCellValue([$lastCol, 2], 'Papers');
            if ($maxAllot > 1) {
                $sh->mergeCells([8, 2, 7 + $maxAllot, 2]);
            }
            $colL = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($lastCol);
            self::head($sh, 'A2:' . $colL . '2');
            foreach ([6, 22, 22, 26, 20, 10, 10] as $i => $w) {
                $sh->getColumnDimensionByColumn($i + 1)->setWidth($w);
            }
            for ($c = 8; $c < $lastCol; $c++) {
                $sh->getColumnDimensionByColumn($c)->setWidth(30);
            }
            $sh->getColumnDimensionByColumn($lastCol)->setWidth(28);
            $r = 3;
            $capTotal = 0;
            $stuTotal = 0;
            if (!$roomsHere) {
                $sh->setCellValue('A3', $s['has_seating'] ? 'No rooms of this centre in this session.' : 'No seating saved for this session yet (Duties > Seating).');
                $r = 4;
            }
            foreach ($roomsHere as $i => $room) {
                $m = $master[mb_strtolower((string) $room['room'])] ?? null;
                $cap = $m !== null ? (int) $m['capacity'] : null;
                $sh->setCellValue([1, $r], $i + 1);
                $sh->setCellValue([2, $r], (string) $room['centre']);
                $sh->setCellValue([3, $r], (string) ($room['floor'] ?? ''));
                $sh->setCellValue([4, $r], $m !== null ? $m['name'] : (string) $room['room']);
                $sh->setCellValue([5, $r], self::deskCapacity($m));
                $sh->setCellValue([6, $r], $cap);
                $sh->setCellValue([7, $r], (int) $room['students']);
                foreach (self::allotted($room) as $k => $text) {
                    $sh->setCellValue([8 + $k, $r], $text);
                }
                $sh->setCellValue([$lastCol, $r], implode(', ', array_column($room['courses'] ?? [], 'code') ?: ($room['course_codes'] ?? [])));
                if ($cap !== null && (int) $room['students'] > $cap) {
                    $sh->getStyle('G' . $r)->getFont()->getColor()->setARGB('FFB91C1C');
                }
                $capTotal += (int) $cap;
                $stuTotal += (int) $room['students'];
                $r++;
            }
            $sh->setCellValue([4, $r], 'Total');
            $sh->setCellValue([6, $r], $capTotal);
            $sh->setCellValue([7, $r], $stuTotal);
            $sh->setCellValue([8, $r], 'Registered: ' . (int) $s['total_students']);
            $sh->getStyle('A' . $r . ':' . $colL . $r)->getFont()->setBold(true);
            $sh->getStyle('A' . $r . ':' . $colL . $r)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFEEF2F9');
            $sh->getStyle('A2:' . $colL . $r)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
            $sh->getStyle('A3:' . $colL . $r)->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);
            $sh->getStyle('A3:A' . $r)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sh->getStyle('F3:G' . $r)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sh->freezePane('A3');
            $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0);

            $summary->fromArray([ddmmyyyy($s['exam_date']), $s['weekday'], $session, $s['time_slot_label'], count($roomsHere), $capTotal, $stuTotal, max(0, $capTotal - $stuTotal), (int) $s['total_students']], null, 'A' . $sr);
            $summary->getCell('A' . $sr)->getHyperlink()->setUrl("sheet://'" . str_replace("'", "''", $sh->getTitle()) . "'!A1");
            $sr++;
        }
        if ($sr === 4) {
            $summary->setCellValue('A4', 'No sessions for this choice.');
        } else {
            $summary->getStyle('A3:I' . ($sr - 1))->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        }
        $summary->freezePane('A4');
        $wb->setActiveSheetIndex(0);
        return $wb;
    }

    private static function head($sheet, string $range): void
    {
        $sheet->getStyle($range)->getFont()->setBold(true);
        $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFDCE5F5');
        $sheet->getStyle($range)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
    }
}

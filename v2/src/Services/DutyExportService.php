<?php

declare(strict_types=1);

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Excel export of a duty roster: date x slot chart, one-row-per-duty roster, per-staff summary. */
class DutyExportService
{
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
        $sheet->freezePane('A2');
    }

    private static function finish(Worksheet $sheet): void
    {
        $range = 'A1:' . $sheet->getHighestColumn() . $sheet->getHighestRow();
        $sheet->getStyle($range)->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
            'alignment' => ['vertical' => Alignment::VERTICAL_TOP],
        ]);
        $sheet->setAutoFilter($range);
    }

    private static function person(array $a): string
    {
        return $a['name'] . ' (' . $a['employee_code'] . ')' . ($a['department_code'] ? ' - ' . $a['department_code'] : '');
    }

    /** Invigilators of a slot as text: room by room when the slot has a seating allotment. */
    private static function invigilatorText(array $s): string
    {
        if (!$s['has_seating']) {
            return implode("\n", array_map([self::class, 'person'], $s['invigilators']));
        }
        $lines = [];
        foreach ($s['rooms'] as $room) {
            $people = array_map([self::class, 'person'], $room['invigilators']);
            $codes = $room['courses'] ? ' [' . implode(', ', array_column($room['courses'], 'code')) . ']' : '';
            $lines[] = "{$room['room']} ({$room['students']}){$codes}: " . ($people ? implode('; ', $people) : '-')
                . ($room['shortfall'] > 0 ? "  [{$room['shortfall']} short]" : '');
        }
        if ($s['unroomed']) {
            $lines[] = 'No room yet: ' . implode('; ', array_map([self::class, 'person'], $s['unroomed']));
        }
        return implode("\n", $lines);
    }

    private static function roleLabel(string $role): string
    {
        return DutyService::roleLabel($role, true);
    }

    /** Deputy Superintendents or reserves of a slot, centre by centre: "DDE: A; B". */
    private static function centreText(array $s, string $key): string
    {
        $lines = [];
        foreach ($s['centres'] as $c) {
            if ($key === 'deputy') {
                if ($c['centre'] === null) {
                    continue;
                }
                $line = $c['deputy'] ? self::person($c['deputy']) : '- [not assigned]';
            } else {
                $people = array_map([self::class, 'person'], $c['reserves']);
                $line = ($people ? implode('; ', $people) : '-') . ($c['reserve_shortfall'] > 0 ? "  [{$c['reserve_shortfall']} short]" : '');
            }
            $lines[] = ($c['centre'] !== null ? $c['centre'] . ': ' : '') . $line;
        }
        return implode("\n", $lines);
    }

    public static function workbook(array $overview): Spreadsheet
    {
        $wb = new Spreadsheet();
        $wb->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $cycle = $overview['cycle'];
        $wb->getProperties()->setTitle('Invigilation Duties - ' . $cycle['title'] . ' ' . $cycle['month_year']);

        // 1. Duty chart: one row per date + slot.
        $chart = $wb->getActiveSheet();
        $chart->setTitle('Duty Chart');
        self::header($chart, ['Date', 'Day', 'Time', 'Papers', 'Students', 'Rooms', 'Invigilators Needed', 'Invigilators (room-wise)', 'Deputy Superintendents (centre-wise)', 'Reserves (centre-wise)', 'Shortfall'],
            [12, 11, 17, 8, 10, 11, 12, 80, 40, 40, 10]);
        $r = 2;
        foreach ($overview['slots'] as $s) {
            $chart->fromArray([
                ddmmyyyy($s['exam_date']), $s['weekday'], $s['time_slot_label'], $s['paper_count'], $s['total_students'],
                $s['has_seating'] ? count($s['rooms']) : 'No seating', $s['required'],
                self::invigilatorText($s),
                self::centreText($s, 'deputy'),
                self::centreText($s, 'reserves'),
                $s['shortfall'] + $s['reserve_shortfall'],
            ], null, "A{$r}", true);
            if ($s['shortfall'] + $s['reserve_shortfall'] > 0) {
                $chart->getStyle("K{$r}")->getFont()->setBold(true)->getColor()->setARGB('FFB91C1C');
            }
            $r++;
        }
        $chart->getStyle('H2:J' . max(2, $r - 1))->getAlignment()->setWrapText(true);
        self::finish($chart);

        // 2. Roster: one row per duty.
        $roster = $wb->createSheet();
        $roster->setTitle('Duty Roster');
        self::header($roster, ['S.No', 'Date', 'Day', 'Time', 'Role', 'Room / Centre', 'Course Code & Name', 'Employee Code', 'Name', 'Department', 'Designation', 'Email', 'Phone', 'Assigned'],
            [7, 12, 11, 17, 12, 16, 50, 15, 28, 44, 22, 30, 14, 10]);
        $roomCourses = [];
        foreach ($overview['slots'] as $s) {
            foreach ($s['rooms'] as $room) {
                $roomCourses[$room['id']] = implode('; ', array_map(fn ($c) => $c['code'] . ' - ' . $c['name'], $room['courses']));
            }
        }
        $r = 2;
        foreach ($overview['slots'] as $s) {
            foreach (array_merge($s['invigilators'], $s['reserves']) as $a) {
                $place = $a['room_name'] ?? ($a['role'] !== 'INVIGILATOR' && $a['centre'] !== null ? 'Centre: ' . $a['centre'] : '');
                $roster->fromArray([
                    $r - 1, ddmmyyyy($s['exam_date']), $s['weekday'], $s['time_slot_label'], self::roleLabel($a['role']),
                    $place, $a['room_id'] !== null ? ($roomCourses[$a['room_id']] ?? '') : '', $a['employee_code'], $a['name'], $a['department_name'] ?? '', $a['designation'] ?? '',
                    $a['email'] ?? '', $a['phone'] ?? '', $a['is_manual'] ? 'Manual' : 'Auto',
                ], null, "A{$r}", true);
                $roster->getCell("F{$r}")->setValueExplicit((string) $place, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $roster->getCell("H{$r}")->setValueExplicit($a['employee_code'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $roster->getCell("M{$r}")->setValueExplicit((string) ($a['phone'] ?? ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $r++;
            }
        }
        self::finish($roster);

        // 3. Staff summary: duty load per person, to check the rotation is even.
        $summary = $wb->createSheet();
        $summary->setTitle('Staff Summary');
        self::header($summary, ['Employee Code', 'Name', 'Department', 'Designation', 'Invigilation', 'Whole-exam role', 'Reserve', 'Total', 'Duty Dates'],
            [15, 28, 44, 22, 12, 12, 10, 8, 70]);
        $r = 2;
        foreach ($overview['staff_load'] as $l) {
            $dates = array_map(fn ($d) => ddmmyyyy($d['exam_date']) . ' ' . $d['time_slot_label']
                . ($d['room'] ? ' ' . $d['room'] : '') . (!empty($d['centre']) ? ' ' . $d['centre'] : '')
                . (['RESERVE' => ' (R)', 'DEPUTY' => ' (DS)'][$d['role']] ?? ''), $l['duties']);
            $summary->fromArray([
                $l['employee_code'], $l['name'], $l['department_name'] ?? '', $l['designation'] ?? '',
                $l['invigilator'],
                $l['is_superintendent'] ? 'Superintendent' : ($l['deputy_centre'] !== null ? 'Deputy Supdt. (' . $l['deputy_centre'] . ')' : ''),
                $l['reserve'], $l['total'], implode('; ', $dates),
            ], null, "A{$r}", true);
            $summary->getCell("A{$r}")->setValueExplicit($l['employee_code'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $r++;
        }
        $summary->getStyle('I2:I' . max(2, $r - 1))->getAlignment()->setWrapText(true);
        self::finish($summary);

        // 4. Superintendent and Deputy Superintendents (whole examination).
        $roles = $wb->createSheet();
        $roles->setTitle('Superintendents');
        self::header($roles, ['Role', 'Centre', 'Days', 'Sessions', 'From', 'To', 'Employee Code', 'Name', 'Department', 'Designation', 'Email', 'Phone'],
            [24, 16, 8, 10, 12, 12, 15, 28, 44, 22, 30, 14]);
        $sup = $overview['superintendent'] ?? null;
        $dates = array_column($overview['slots'], 'exam_date');
        $rowsOut = [['Superintendent', 'All centres', count(array_unique($dates)), count($overview['slots']),
            $dates ? ddmmyyyy(min($dates)) : '', $dates ? ddmmyyyy(max($dates)) : '', $sup]];
        foreach ($overview['centre_deputies'] ?? [] as $c) {
            $rowsOut[] = ['Deputy Superintendent', $c['centre'], $c['days'], $c['sessions'],
                $c['first_date'] ? ddmmyyyy($c['first_date']) : '', $c['last_date'] ? ddmmyyyy($c['last_date']) : '', $c['deputy']];
        }
        $r = 2;
        foreach ($rowsOut as [$role, $centre, $days, $sessions, $from, $to, $p]) {
            $roles->fromArray([$role, $centre, $days, $sessions, $from, $to,
                $p['employee_code'] ?? 'NOT ASSIGNED', $p['name'] ?? '', $p['department_name'] ?? '', $p['designation'] ?? '',
                $p['email'] ?? '', $p['phone'] ?? ''], null, "A{$r}", true);
            $roles->getCell("G{$r}")->setValueExplicit((string) ($p['employee_code'] ?? 'NOT ASSIGNED'), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $roles->getCell("L{$r}")->setValueExplicit((string) ($p['phone'] ?? ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $r++;
        }
        self::finish($roles);

        $wb->setActiveSheetIndex(0);
        return $wb;
    }
}

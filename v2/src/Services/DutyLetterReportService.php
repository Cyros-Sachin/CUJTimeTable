<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Duty letter email report (Excel): who received their duty letter and who did not.
 *   Summary       counts per status
 *   Staff Status  one row per person who gets a letter, people still needing one first
 *   Email Log     every send attempt, newest first
 * Status of a person = their latest attempt (duty_letter_emails), as on the Duties page.
 */
class DutyLetterReportService
{
    public const NOT_SENT = 'Not sent';
    public const NO_EMAIL = 'No email address';
    public const FAILED = 'Failed';
    public const CHANGED = 'Sent - duties changed since';
    public const SENT = 'Sent';

    /** Status order: people who still need a letter first. */
    private const ORDER = [self::FAILED => 0, self::CHANGED => 1, self::NOT_SENT => 2, self::NO_EMAIL => 3, self::SENT => 4];
    private const COLOR = [self::FAILED => 'FFFDE2E2', self::CHANGED => 'FFFFF4D6', self::NOT_SENT => 'FFFFF4D6',
        self::NO_EMAIL => 'FFF1F5F9', self::SENT => 'FFE7F6EC'];

    /** One person's status label, from DutyLetterMailService::annotate()'s letter_email. */
    public static function statusLabel(array $person): string
    {
        $le = $person['letter_email'] ?? [];
        $hasEmail = filter_var(trim((string) ($person['email'] ?? '')), FILTER_VALIDATE_EMAIL) !== false;
        return match (true) {
            ($le['status'] ?? null) === 'SENT' => !empty($le['changed']) ? self::CHANGED : self::SENT,
            ($le['status'] ?? null) === 'FAILED' => self::FAILED,
            !$hasEmail => self::NO_EMAIL,
            default => self::NOT_SENT,
        };
    }

    /** $overview: DutyService::overview() passed through DutyLetterMailService::annotate(). */
    public static function workbook(array $overview): Spreadsheet
    {
        $rosterId = (int) $overview['roster']['id'];
        $stmt = Db::conn()->prepare(
            'SELECT e.staff_id, e.email, e.status, e.error, e.duty_count, e.sent_at, u.name AS sent_by
             FROM duty_letter_emails e LEFT JOIN users u ON u.id = e.sent_by
             WHERE e.roster_id = :r ORDER BY e.id DESC'
        );
        $stmt->execute(['r' => $rosterId]);
        $log = $stmt->fetchAll();
        $attempts = [];
        foreach ($log as $row) {
            $attempts[(int) $row['staff_id']] = ($attempts[(int) $row['staff_id']] ?? 0) + 1;
        }

        $people = [];
        foreach ($overview['staff_load'] as $p) {
            if (!DutyService::hasLetter($p)) {
                continue;
            }
            $people[] = $p + ['status_label' => self::statusLabel($p)];
        }
        usort($people, fn ($a, $b) => [self::ORDER[$a['status_label']], (string) $a['department_name'], $a['name']]
            <=> [self::ORDER[$b['status_label']], (string) $b['department_name'], $b['name']]);
        $byId = array_column($overview['staff_load'], null, 'staff_id');

        $wb = new Spreadsheet();
        $wb->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $cycle = $overview['cycle'];
        $wb->getProperties()->setTitle('Duty Letter Emails - ' . $cycle['title'] . ' ' . $cycle['month_year']);

        // Summary
        $sum = $wb->getActiveSheet();
        $sum->setTitle('Summary');
        $sum->setCellValue('A1', 'Duty letter emails - ' . $cycle['title'] . ' - ' . $cycle['month_year']);
        $sum->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $sum->setCellValue('A2', 'Report taken ' . date('d-m-Y H:i') . '. Status = the latest send attempt of each person.');
        $counts = array_fill_keys(array_keys(self::ORDER), 0);
        foreach ($people as $p) {
            $counts[$p['status_label']]++;
        }
        $rows = [
            ['Staff who get a duty letter', count($people), ''],
            [self::SENT, $counts[self::SENT], 'Received the current letter'],
            [self::CHANGED, $counts[self::CHANGED], 'Emailed, but their duties changed afterwards: send again'],
            [self::FAILED, $counts[self::FAILED], 'The last attempt failed (see Error): send again'],
            [self::NOT_SENT, $counts[self::NOT_SENT], 'Has an email address, never emailed'],
            [self::NO_EMAIL, $counts[self::NO_EMAIL], 'Add the address in Admin > Duty Staff, or hand the letter over'],
            ['Send attempts in the log', count($log), ''],
        ];
        self::header($sum, ['Status', 'Staff', 'Meaning'], [30, 10, 62], 4);
        $r = 5;
        foreach ($rows as $row) {
            $sum->fromArray($row, null, "A{$r}", true);
            if (isset(self::COLOR[$row[0]])) {
                self::fill($sum, "A{$r}:C{$r}", self::COLOR[$row[0]]);
            }
            $r++;
        }
        $sum->getStyle('A5:A5')->getFont()->setBold(true);

        // Staff Status
        $st = $wb->createSheet();
        self::header($st, ['S.No', 'Status', 'Employee Code', 'Name', 'Department', 'Designation', 'Duty', 'Email on file', 'Last sent to',
            'Last attempt', 'Attempts', 'Error'], [6, 24, 13, 26, 36, 20, 16, 30, 30, 17, 9, 40]);
        $st->setTitle('Staff Status');
        $r = 2;
        foreach ($people as $i => $p) {
            $le = $p['letter_email'] ?? [];
            $role = !empty($p['is_superintendent']) ? 'Superintendent'
                : (!empty($p['deputy_centre']) ? 'Deputy Supdt. (' . $p['deputy_centre'] . ')' : $p['total'] . ' duty(ies)');
            $st->fromArray([$i + 1, $p['status_label'], '', $p['name'], (string) $p['department_name'], (string) $p['designation'], $role,
                (string) ($p['email'] ?? ''), (string) ($le['email'] ?? ''), !empty($le['sent_at']) ? date('d-m-Y H:i', strtotime($le['sent_at'])) : '',
                $attempts[$p['staff_id']] ?? 0, (string) ($le['error'] ?? '')], null, "A{$r}", true);
            $st->getCell("C{$r}")->setValueExplicit((string) $p['employee_code'], DataType::TYPE_STRING);
            self::fill($st, "A{$r}:L{$r}", self::COLOR[$p['status_label']]);
            $r++;
        }
        $st->setAutoFilter('A1:L' . max(1, $r - 1));

        // Email Log
        $lg = $wb->createSheet();
        self::header($lg, ['Sent at', 'Employee Code', 'Name', 'Department', 'Sent to', 'Result', 'Duties in letter', 'Sent by', 'Error'],
            [17, 13, 26, 36, 30, 9, 9, 20, 40]);
        $lg->setTitle('Email Log');
        $r = 2;
        foreach ($log as $row) {
            $p = $byId[(int) $row['staff_id']] ?? null;
            $lg->fromArray([date('d-m-Y H:i', strtotime($row['sent_at'])), '', $p['name'] ?? ('Staff #' . $row['staff_id']), (string) ($p['department_name'] ?? ''),
                $row['email'], $row['status'] === 'SENT' ? 'Sent' : 'Failed', (int) $row['duty_count'], (string) ($row['sent_by'] ?? ''), (string) ($row['error'] ?? '')],
                null, "A{$r}", true);
            $lg->getCell("B{$r}")->setValueExplicit((string) ($p['employee_code'] ?? ''), DataType::TYPE_STRING);
            if ($row['status'] !== 'SENT') {
                self::fill($lg, "A{$r}:I{$r}", self::COLOR[self::FAILED]);
            }
            $r++;
        }
        $lg->setAutoFilter('A1:I' . max(1, $r - 1));

        $wb->setActiveSheetIndex(0);
        return $wb;
    }

    private static function header(Worksheet $sheet, array $headers, array $widths, int $row = 1): void
    {
        foreach ($headers as $i => $h) {
            $sheet->setCellValue([$i + 1, $row], $h);
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($widths[$i]);
        }
        $last = $sheet->getHighestColumn();
        $sheet->getStyle("A{$row}:{$last}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1E3A8A']],
        ]);
        $sheet->freezePane('A' . ($row + 1));
    }

    private static function fill(Worksheet $sheet, string $range, string $argb): void
    {
        $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($argb);
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\HttpException;
use PDO;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Roll lists of an exam cycle, for the roll-wise seating plan: one list per programme + semester
 * (optionally per paper, for electives), in roll order. Uploaded from Excel (Programme, Semester,
 * Roll No, optional Name and Course Code); a roll cell may hold a range "25BOT001-25BOT045".
 * Uploading a programme + semester replaces its list; other lists are kept.
 */
class RollService
{
    public const HEADERS = ['Programme', 'Semester', 'Roll No', 'Name', 'Course Code'];
    private const MAX_ROWS = 20000;
    private const MAX_SIZE = 5 * 1024 * 1024;
    private const MAX_RANGE = 1000;

    /** Programme + semester of the cycle's regular papers: [key => {program, semester, codes[code => students], students}]. */
    public static function programmes(int $cycleId): array
    {
        $stmt = Db::conn()->prepare(
            "SELECT p.name AS program, e.semester, e.course_code, MAX(e.student_count) AS students
             FROM exam_entries e JOIN programs p ON p.id = e.program_id
             WHERE e.exam_cycle_id = :c AND e.exam_type = 'REGULAR'
             GROUP BY p.name, e.semester, e.course_code
             ORDER BY p.name, e.semester, e.course_code"
        );
        $stmt->execute(['c' => $cycleId]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $k = DutyService::programKey($r['program'], (int) $r['semester']);
            $out[$k] ??= ['program' => trim((string) $r['program']), 'semester' => (int) $r['semester'], 'codes' => [], 'students' => 0];
            $code = strtoupper(trim((string) $r['course_code']));
            $out[$k]['codes'][$code] = (int) $r['students'];
            $out[$k]['students'] = max($out[$k]['students'], (int) $r['students']);
        }
        return $out;
    }

    /**
     * Roll lists keyed "programKey|CODE" ('' code = whole programme + semester), each a list of
     * ['roll' => ..., 'name' => ...] in roll order.
     */
    public static function pools(int $cycleId): array
    {
        $stmt = Db::conn()->prepare('SELECT program, semester, course_code, roll_no, student_name FROM exam_roll_numbers
            WHERE exam_cycle_id = :c ORDER BY program, semester, course_code, seq');
        $stmt->execute(['c' => $cycleId]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[self::poolKey($r['program'], (int) $r['semester'], (string) $r['course_code'])][] = ['roll' => $r['roll_no'], 'name' => $r['student_name']];
        }
        return $out;
    }

    public static function poolKey(string $program, int $semester, string $code = ''): string
    {
        return DutyService::programKey($program, $semester) . '|' . strtoupper(trim($code));
    }

    /** Per programme + semester of the cycle: students on the date sheet and rolls uploaded. */
    public static function summary(int $cycleId): array
    {
        DutyService::cycle($cycleId);
        $progs = self::programmes($cycleId);
        $stmt = Db::conn()->prepare('SELECT program, semester, course_code, COUNT(*) AS n FROM exam_roll_numbers WHERE exam_cycle_id = :c GROUP BY program, semester, course_code');
        $stmt->execute(['c' => $cycleId]);
        $counts = [];
        foreach ($stmt->fetchAll() as $r) {
            $counts[DutyService::programKey($r['program'], (int) $r['semester'])][strtoupper((string) $r['course_code'])] = (int) $r['n'];
        }
        $rows = [];
        foreach ($progs as $k => $p) {
            $c = $counts[$k] ?? [];
            $byCode = array_diff_key($c, ['' => true]);
            $rows[] = ['program' => $p['program'], 'semester' => $p['semester'], 'students' => $p['students'],
                'codes' => array_keys($p['codes']), 'rolls' => $c[''] ?? 0, 'paper_rolls' => $byCode,
                'complete' => ($c[''] ?? 0) >= $p['students'] || ($byCode && count(array_filter($p['codes'], fn ($n, $code) => ($byCode[$code] ?? ($c[''] ?? 0)) >= $n, ARRAY_FILTER_USE_BOTH)) === count($p['codes']))];
            unset($counts[$k]);
        }
        // Lists for programmes no longer on the date sheet.
        $stale = [];
        foreach ($counts as $k => $c) {
            $stale[] = ['key' => $k, 'rolls' => array_sum($c)];
        }
        return ['programmes' => $rows, 'total_rolls' => array_sum(array_map(fn ($r) => $r['rolls'] + array_sum($r['paper_rolls']), $rows)),
            'with_rolls' => count(array_filter($rows, fn ($r) => $r['rolls'] > 0 || $r['paper_rolls'])), 'stale' => $stale];
    }

    public static function clear(int $cycleId): int
    {
        DutyService::cycle($cycleId);
        $stmt = Db::conn()->prepare('DELETE FROM exam_roll_numbers WHERE exam_cycle_id = :c');
        $stmt->execute(['c' => $cycleId]);
        return $stmt->rowCount();
    }

    /** "25BOT001-25BOT045" / "25BOT001 - 045" / "101 to 140" -> the rolls in between; null when not a range. */
    public static function expandRange(string $text): ?array
    {
        if (!preg_match('/^([A-Za-z0-9\/._]*?)(\d+)\s*(?:-|–|—|\bto\b)\s*([A-Za-z0-9\/._]*?)(\d+)$/u', trim($text), $m)) {
            return null;
        }
        [, $p1, $n1, $p2, $n2] = $m;
        if ($p2 !== '' && strcasecmp($p1, $p2) !== 0) {
            return null;
        }
        $a = (int) $n1;
        $b = (int) $n2;
        if ($b < $a || $b - $a + 1 > self::MAX_RANGE) {
            return null;
        }
        $width = strlen($n1);
        $out = [];
        for ($i = $a; $i <= $b; $i++) {
            $out[] = $p1 . str_pad((string) $i, $width, '0', STR_PAD_LEFT);
        }
        return $out;
    }

    public static function template(int $cycleId): Spreadsheet
    {
        $progs = self::programmes($cycleId);
        $wb = new Spreadsheet();
        $sheet = $wb->getActiveSheet();
        $sheet->setTitle('Roll Numbers');
        foreach (self::HEADERS as $i => $h) {
            $sheet->setCellValue([$i + 1, 1], $h);
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth([40, 10, 26, 30, 14][$i]);
        }
        $sheet->getStyle('A1:E1')->getFont()->setBold(true);
        $sheet->getStyle('A1:E1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFDCE5F5');
        // Existing lists, or one example line per programme.
        $pools = self::pools($cycleId);
        $r = 2;
        foreach ($progs as $k => $p) {
            $listed = false;
            foreach ($pools as $pk => $list) {
                if (!str_starts_with($pk, $k . '|')) {
                    continue;
                }
                $code = substr($pk, strlen($k) + 1);
                foreach ($list as $x) {
                    $sheet->setCellValue([1, $r], $p['program']);
                    $sheet->setCellValue([2, $r], $p['semester']);
                    $sheet->setCellValueExplicit([3, $r], $x['roll'], DataType::TYPE_STRING);
                    $sheet->setCellValue([4, $r], $x['name']);
                    $sheet->setCellValue([5, $r], $code !== '' ? $code : null);
                    $r++;
                    $listed = true;
                }
            }
            if (!$listed && $r < 12) {
                $sheet->setCellValue([1, $r], $p['program']);
                $sheet->setCellValue([2, $r], $p['semester']);
                $sheet->setCellValueExplicit([3, $r], 'e.g. 25ABC001-25ABC0' . str_pad((string) min(99, max(1, $p['students'])), 2, '0', STR_PAD_LEFT), DataType::TYPE_STRING);
                $sheet->getStyle('A' . $r . ':E' . $r)->getFont()->getColor()->setARGB('FF9CA3AF');
                $r++;
            }
        }
        $sheet->freezePane('A2');

        $list = $wb->createSheet();
        $list->setTitle('Programmes');
        $list->fromArray(['Programme (use this name)', 'Semester', 'Papers this cycle', 'Students (largest paper)', 'Rolls uploaded'], null, 'A1');
        $list->getStyle('A1:E1')->getFont()->setBold(true);
        foreach ([44, 10, 50, 22, 16] as $i => $w) {
            $list->getColumnDimensionByColumn($i + 1)->setWidth($w);
        }
        $summary = self::summary($cycleId)['programmes'];
        foreach ($summary as $i => $p) {
            $list->fromArray([$p['program'], $p['semester'], implode(', ', $p['codes']), $p['students'], $p['rolls'] + array_sum($p['paper_rolls'])], null, 'A' . ($i + 2));
        }
        $notes = $wb->createSheet();
        $notes->setTitle('Notes');
        foreach ([
            'One row per student, or one row per range: "25BOT001-25BOT045" adds 25BOT001, 25BOT002, ... 25BOT045.',
            'Programme must be written as on the Programmes sheet (the names of the date sheet); Semester as a number.',
            'Rows are kept in the order given: the seating plan seats each programme in this roll order, room after room.',
            'Course Code (optional): only for electives, when not every student of the programme + semester writes the paper. Rows with a code are used for that paper; rows without a code for every other paper.',
            'Uploading replaces the lists of the programmes + semesters in the file; other programmes keep their lists.',
            'The grey example rows are ignored (a roll starting "e.g." is skipped).',
        ] as $i => $line) {
            $notes->setCellValue('A' . ($i + 1), $line);
        }
        $notes->getColumnDimension('A')->setWidth(140);
        $wb->setActiveSheetIndex(0);
        return $wb;
    }

    /** @return array{lists:int, rolls:int, replaced:int, warnings:list<array>, saved:bool} */
    public static function import(int $cycleId, array $file, bool $dryRun): array
    {
        DutyService::cycle($cycleId);
        if (empty($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpException(422, 'UPLOAD_INVALID', 'No file uploaded', ['rows' => []]);
        }
        if ($file['size'] > self::MAX_SIZE) {
            throw new HttpException(422, 'UPLOAD_INVALID', 'File exceeds the 5 MB limit', ['rows' => []]);
        }
        $ext = strtolower((string) pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($ext !== 'xlsx' || file_get_contents($file['tmp_name'], false, null, 0, 2) !== 'PK') {
            throw new HttpException(422, 'UPLOAD_INVALID', 'Upload the roll list as an .xlsx file', ['rows' => []]);
        }
        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $sheet = $reader->load($file['tmp_name'])->getSheet(0);
        } catch (\Throwable) {
            throw new HttpException(422, 'UPLOAD_INVALID', 'Could not read the uploaded file', ['rows' => []]);
        }
        $highest = min($sheet->getHighestDataRow(), self::MAX_ROWS + 10);
        $lastCol = min(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 20);
        $cell = static fn (int $c, int $r): string => trim((string) preg_replace('/\s+/u', ' ', (string) $sheet->getCell([$c, $r])->getValue()));

        $map = null;
        $headerRow = 0;
        for ($r = 1; $r <= min(10, $highest) && $map === null; $r++) {
            $cols = [];
            for ($c = 1; $c <= $lastCol; $c++) {
                $h = mb_strtolower($cell($c, $r));
                $key = match (true) {
                    $h === '' => null,
                    (bool) preg_match('/roll|enrol/', $h) => 'roll',
                    (bool) preg_match('/course|paper|code/', $h) => 'code',
                    (bool) preg_match('/programme|program|course\s*name|class/', $h) => 'program',
                    (bool) preg_match('/sem/', $h) => 'semester',
                    (bool) preg_match('/name|student/', $h) => 'name',
                    default => null,
                };
                if ($key !== null && !isset($cols[$key])) {
                    $cols[$key] = $c;
                }
            }
            if (isset($cols['program'], $cols['semester'], $cols['roll'])) {
                $map = $cols;
                $headerRow = $r;
            }
        }
        if ($map === null) {
            throw new HttpException(422, 'UPLOAD_INVALID', 'Header row not found', ['rows' => [['row' => 1, 'field' => 'header', 'message' => 'Expected columns: ' . implode(', ', self::HEADERS)]]]);
        }

        $progs = self::programmes($cycleId);
        $errors = [];
        $warnings = [];
        $lists = [];      // poolKey => {program, semester, code, rolls[roll => name]}
        for ($r = $headerRow + 1; $r <= $highest; $r++) {
            $get = static fn (string $k): string => isset($map[$k]) ? $cell($map[$k], $r) : '';
            $program = $get('program');
            $semRaw = $get('semester');
            $rollRaw = $get('roll');
            if ($program === '' && $semRaw === '' && $rollRaw === '') {
                continue;
            }
            if (stripos($rollRaw, 'e.g.') === 0) {
                continue;
            }
            if ($program === '' || $rollRaw === '') {
                $errors[] = ['row' => $r, 'field' => $program === '' ? 'program' : 'roll', 'message' => 'Programme and Roll No are required'];
                continue;
            }
            if (!preg_match('/(\d+)/', $semRaw, $sm) || (int) $sm[1] < 1 || (int) $sm[1] > 12) {
                $errors[] = ['row' => $r, 'field' => 'semester', 'message' => 'Semester must be a number from 1 to 12'];
                continue;
            }
            $sem = (int) $sm[1];
            $pk = DutyService::programKey($program, $sem);
            if (!isset($progs[$pk])) {
                $errors[] = ['row' => $r, 'field' => 'program', 'message' => "\"{$program}\" semester {$sem} has no papers in this exam cycle (see the Programmes sheet of the template for the names)"];
                continue;
            }
            $code = strtoupper($get('code'));
            if ($code !== '' && !isset($progs[$pk]['codes'][$code])) {
                $errors[] = ['row' => $r, 'field' => 'code', 'message' => "{$code} is not a paper of {$progs[$pk]['program']} semester {$sem} in this cycle"];
                continue;
            }
            $rolls = self::expandRange($rollRaw) ?? [$rollRaw];
            $name = $get('name');
            $key = $pk . '|' . $code;
            $lists[$key] ??= ['program' => $progs[$pk]['program'], 'semester' => $sem, 'code' => $code, 'rolls' => []];
            foreach ($rolls as $roll) {
                if (mb_strlen($roll) > 40) {
                    $errors[] = ['row' => $r, 'field' => 'roll', 'message' => 'Roll No may have 40 characters'];
                    continue 2;
                }
                if (isset($lists[$key]['rolls'][$roll])) {
                    $warnings[] = ['row' => $r, 'message' => "{$roll} is listed twice for {$progs[$pk]['program']} semester {$sem}: kept once"];
                    continue;
                }
                $lists[$key]['rolls'][$roll] = count($rolls) === 1 && $name !== '' ? mb_substr($name, 0, 120) : null;
            }
        }
        if ($errors) {
            throw new HttpException(422, 'UPLOAD_INVALID', count($errors) . ' row(s) failed validation', ['rows' => array_slice($errors, 0, 200)]);
        }
        if (!$lists) {
            throw new HttpException(422, 'UPLOAD_INVALID', 'No roll numbers in the file', ['rows' => []]);
        }
        foreach ($lists as $l) {
            $need = $l['code'] !== '' ? $progs[DutyService::programKey($l['program'], $l['semester'])]['codes'][$l['code']] : $progs[DutyService::programKey($l['program'], $l['semester'])]['students'];
            if (count($l['rolls']) < $need) {
                $warnings[] = ['row' => null, 'message' => "{$l['program']} semester {$l['semester']}" . ($l['code'] !== '' ? " ({$l['code']})" : '') . ': ' . count($l['rolls']) . " rolls for {$need} students on the date sheet; the rest are printed as serial numbers"];
            }
        }

        $replaced = 0;
        $run = function (PDO $pdo) use ($cycleId, $lists, &$replaced): void {
            $del = $pdo->prepare('DELETE FROM exam_roll_numbers WHERE exam_cycle_id = :c AND program = :p AND semester = :s');
            $ins = $pdo->prepare('INSERT INTO exam_roll_numbers (exam_cycle_id, program, semester, course_code, roll_no, student_name, seq) VALUES (:c, :p, :s, :code, :roll, :name, :seq)');
            $done = [];
            foreach ($lists as $l) {
                $pk = DutyService::programKey($l['program'], $l['semester']);
                if (!isset($done[$pk])) {
                    $del->execute(['c' => $cycleId, 'p' => $l['program'], 's' => $l['semester']]);
                    $replaced += $del->rowCount();
                    $done[$pk] = true;
                }
                $seq = 0;
                foreach ($l['rolls'] as $roll => $name) {
                    $ins->execute(['c' => $cycleId, 'p' => $l['program'], 's' => $l['semester'], 'code' => $l['code'], 'roll' => (string) $roll, 'name' => $name, 'seq' => ++$seq]);
                }
            }
        };
        if (!$dryRun) {
            Db::transaction($run);
        }
        return ['lists' => count($lists), 'rolls' => array_sum(array_map(fn ($l) => count($l['rolls']), $lists)),
            'replaced' => $replaced, 'warnings' => $warnings, 'saved' => !$dryRun];
    }
}

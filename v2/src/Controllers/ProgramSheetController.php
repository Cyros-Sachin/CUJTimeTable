<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\AuditService;
use App\Services\PdfService;

/**
 * Program-wise date sheet: every semester of one program in a single continuous table.
 *
 * Scope is picked by the query:
 *   program_id            -> that program only
 *   department_id only    -> all programs of that department
 *   neither               -> all programs of all departments (one datesheet per department)
 *
 * Coordinators are pinned to their own department (other departments' programs 404,
 * and "all departments" collapses to their own department).
 */
class ProgramSheetController
{
    private const RULES = [
        'cycle_id' => ['required', 'int', 'min:1'],
        'exam_type' => ['required', 'string', 'in:REGULAR,REAPPEAR'],
        'program_id' => ['int', 'min:1'],
        'department_id' => ['int', 'min:1'],
    ];

    /** Program + its department, scoped to the caller. */
    private static function program(array $user, int $programId): array
    {
        $stmt = Db::conn()->prepare(
            'SELECT p.id, p.name, p.code, p.department_id, d.name AS department_name, d.code AS department_code
             FROM programs p JOIN departments d ON d.id = p.department_id WHERE p.id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $programId]);
        $program = $stmt->fetch();
        if (!$program) {
            throw new HttpException(404, 'NOT_FOUND', 'Program not found');
        }
        if ($user['role'] === 'DEPT_COORDINATOR' && (int) $program['department_id'] !== (int) $user['department_id']) {
            throw new HttpException(404, 'NOT_FOUND', 'Program not found');
        }
        return $program;
    }

    /**
     * Adds $n to the number at the end of a serial, keeping its zero padding:
     * "CUJ/Exam/2026/045" + 2 -> "CUJ/Exam/2026/047". A serial that does not end
     * in digits (or none at all) is returned unchanged.
     */
    private static function serialPlus(?string $serial, int $n): ?string
    {
        if ($serial === null || $n === 0 || !preg_match('/^(.*?)(\d+)$/s', $serial, $m)) {
            return $serial;
        }
        $next = (string) ((int) $m[2] + $n);
        return $m[1] . str_pad($next, strlen($m[2]), '0', STR_PAD_LEFT);
    }

    private static function department(int $departmentId): array
    {
        $stmt = Db::conn()->prepare('SELECT id, name, code FROM departments WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $departmentId]);
        $dept = $stmt->fetch();
        if (!$dept) {
            throw new HttpException(404, 'NOT_FOUND', 'Department not found');
        }
        return $dept;
    }

    /**
     * Resolves the request to a scope: ['program' => ?array, 'department' => ?array].
     * Both null means all departments.
     */
    private static function scope(array $user, array $q): array
    {
        if (!empty($q['program_id'])) {
            return ['program' => self::program($user, $q['program_id']), 'department' => null];
        }
        $deptId = $q['department_id'] ?? null;
        if ($user['role'] === 'DEPT_COORDINATOR') {
            if ($deptId && (int) $deptId !== (int) $user['department_id']) {
                throw new HttpException(404, 'NOT_FOUND', 'Department not found');
            }
            $deptId = (int) $user['department_id'];
        }
        return ['program' => null, 'department' => $deptId ? self::department((int) $deptId) : null];
    }

    /** WHERE fragment + params for the scope. */
    private static function scopeFilter(array $scope, array $q): array
    {
        $where = 'e.exam_cycle_id = :cycle AND e.exam_type = :type';
        $params = ['cycle' => $q['cycle_id'], 'type' => $q['exam_type']];
        if ($scope['program']) {
            $where .= ' AND e.program_id = :prog';
            $params['prog'] = $scope['program']['id'];
        } elseif ($scope['department']) {
            $where .= ' AND p.department_id = :dept';
            $params['dept'] = $scope['department']['id'];
        }
        return [$where, $params];
    }

    /** Per program + semester counts and date ranges for the chosen scope. */
    public function summary(Request $request): void
    {
        $user = Auth::requireLogin();
        $q = Validator::validate($request->query, self::RULES);
        $scope = self::scope($user, $q);
        [$where, $params] = self::scopeFilter($scope, $q);

        $stmt = Db::conn()->prepare(
            "SELECT d.id AS department_id, d.name AS department_name, p.id AS program_id, p.name AS program_name,
                    e.semester, COUNT(*) AS course_count, MIN(e.exam_date) AS first_date, MAX(e.exam_date) AS last_date
             FROM exam_entries e
             JOIN programs p ON p.id = e.program_id
             JOIN departments d ON d.id = p.department_id
             WHERE {$where}
             GROUP BY d.id, d.name, p.id, p.name, e.semester
             ORDER BY d.name ASC, p.name ASC, e.semester ASC"
        );
        $stmt->execute($params);
        $rows = array_map(static function ($row) {
            foreach (['department_id', 'program_id', 'semester', 'course_count'] as $k) {
                $row[$k] = (int) $row[$k];
            }
            return $row;
        }, $stmt->fetchAll());

        Response::json($rows);
    }

    /** One PDF covering all semesters of the chosen program(s), semester groups in one table. */
    public function pdf(Request $request): void
    {
        $user = Auth::requireLogin();
        $q = Validator::validate($request->query, self::RULES + ['download' => ['int']]);
        $download = (bool) ($q['download'] ?? 0);
        $scope = self::scope($user, $q);
        [$where, $params] = self::scopeFilter($scope, $q);

        $pdo = Db::conn();
        $cycleStmt = $pdo->prepare('SELECT id, title, month_year FROM exam_cycles WHERE id = :id');
        $cycleStmt->execute(['id' => $q['cycle_id']]);
        $cycle = $cycleStmt->fetch();
        if (!$cycle) {
            throw new HttpException(404, 'NOT_FOUND', 'Exam cycle not found');
        }

        $entryStmt = $pdo->prepare(
            "SELECT e.exam_date, e.semester, e.course_code, e.course_name, ts.label AS time_slot_label, ts.start_time,
                    p.id AS program_id, p.name AS program_name, d.id AS department_id, d.name AS department_name
             FROM exam_entries e
             JOIN time_slots ts ON ts.id = e.time_slot_id
             JOIN programs p ON p.id = e.program_id
             JOIN departments d ON d.id = p.department_id
             WHERE {$where}
             ORDER BY d.name ASC, p.name ASC, e.semester ASC, e.exam_date ASC, ts.start_time ASC, e.course_code ASC"
        );
        $entryStmt->execute($params);
        $rows = $entryStmt->fetchAll();
        if (!$rows) {
            throw new HttpException(404, 'NOT_FOUND', 'No entries found for this selection/type in the selected cycle yet');
        }

        // department -> [program+semester groups]
        $byDept = [];
        foreach ($rows as $row) {
            $d = (int) $row['department_id'];
            $key = $row['program_id'] . '-' . $row['semester'];
            $byDept[$d] ??= ['departmentName' => $row['department_name'], 'semesters' => [], 'rows' => []];
            $byDept[$d]['semesters'][$key] ??= ['programName' => $row['program_name'], 'semester' => (int) $row['semester'], 'rows' => []];
            $byDept[$d]['semesters'][$key]['rows'][] = $row;
            $byDept[$d]['rows'][] = $row;
        }

        $extras = pdf_extras($user, $request->query);
        $base = [
            'issuedOn' => $extras['issued_on'] ?? date('Y-m-d'), 'cycleTitle' => $cycle['title'], 'cycleMonthYear' => $cycle['month_year'],
            'semester' => null, 'examType' => $q['exam_type'],
        ];
        // One datesheet per department, each listing all its programs/semesters.
        // With several departments, each sheet gets its own serial: the entered one, then +1, +2, …
        $sheets = [];
        foreach (array_values($byDept) as $i => $dept) {
            $sheets[] = $base + [
                'serial' => self::serialPlus($extras['serial'], $i),
                'departmentName' => $dept['departmentName'],
                'programName' => $scope['program'] ? $scope['program']['name'] : null,
                'rows' => $dept['rows'],
                'groups' => [['departmentName' => $dept['departmentName'], 'semesters' => array_values($dept['semesters'])]],
            ];
        }

        if (count($sheets) === 1) {
            $pdfBinary = PdfService::renderDatesheetPdf($sheets[0] + ['serial' => $extras['serial'], 'note' => $extras['note'], 'tag' => $extras['tag']]);
        } else {
            $pdfBinary = PdfService::renderCombinedDatesheetPdf($sheets, $extras);
        }

        $examLabel = $q['exam_type'] === 'REAPPEAR' ? 'Reappear' : 'Regular';
        $cycleSlug = preg_replace('/[,\s]+/', '-', $cycle['month_year']);
        if ($scope['program']) {
            $p = $scope['program'];
            $entityId = (string) $p['id'];
            $filename = "Datesheet_{$p['department_code']}_{$p['code']}_AllSem_{$examLabel}_{$cycleSlug}.pdf";
        } elseif ($scope['department']) {
            $entityId = 'dept-' . $scope['department']['id'];
            $filename = "Datesheet_{$scope['department']['code']}_AllPrograms_{$examLabel}_{$cycleSlug}.pdf";
        } else {
            $entityId = 'all';
            $filename = "Datesheet_AllDepartments_AllPrograms_{$examLabel}_{$cycleSlug}.pdf";
        }

        AuditService::log((int) $user['id'], 'PDF_EXPORT', 'datesheet_program', $entityId . '-' . $q['exam_type'], ['cycleId' => $q['cycle_id'], 'departments' => count($sheets), 'serial' => $extras['serial']], $request->ip);

        Response::streamPdf($pdfBinary, $filename, $download);
    }
}

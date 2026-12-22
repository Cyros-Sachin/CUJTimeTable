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
use App\Services\RoomService;

/** Admin > Rooms & Capacity, and the rooms + automatic seating of an exam cycle (EXAM_CELL only). */
class RoomController
{
    public function index(Request $request): void
    {
        Auth::requireRole('EXAM_CELL');
        Response::json(RoomService::all());
    }

    public function template(Request $request): void
    {
        Auth::requireRole('EXAM_CELL');
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx(RoomService::template());
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="Rooms_Seating_Capacity.xlsx"');
        header('Cache-Control: no-store');
        $writer->save('php://output');
        exit;
    }

    public function import(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $dryRun = (string) $request->input('dry_run', 'false') === 'true';
        $result = RoomService::import($_FILES['file'] ?? [], $dryRun);
        if (!$dryRun) {
            AuditService::log((int) $user['id'], 'ADMIN_BULK_IMPORT', 'exam_rooms', null,
                ['inserted' => $result['inserted'], 'updated' => $result['updated']], $request->ip);
        }
        Response::json($result, $dryRun ? 200 : 201);
    }

    public function create(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $data = Validator::validate($request->all(), RoomService::RULES);
        $id = RoomService::create($data);
        AuditService::log((int) $user['id'], 'ADMIN_CREATE', 'exam_rooms', (string) $id, $data, $request->ip);
        Response::json(RoomService::find($id), 201);
    }

    public function update(Request $request, array $params): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $id = (int) $params['id'];
        $body = $request->all();
        $data = Validator::validate($body, RoomService::RULES);
        // Optional text fields sent as '' mean "clear it" (the validator drops empty values).
        foreach (['floor', 'notes', 'seats_per_desk', 'layout', 'seat_mask'] as $f) {
            if (array_key_exists($f, $body) && ($body[$f] === '' || $body[$f] === null)) {
                $data[$f] = null;
            }
        }
        RoomService::update($id, $data);
        AuditService::log((int) $user['id'], 'ADMIN_UPDATE', 'exam_rooms', (string) $id, $data, $request->ip);
        Response::json(RoomService::find($id));
    }

    public function destroy(Request $request, array $params): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $id = (int) $params['id'];
        RoomService::delete($id);
        AuditService::log((int) $user['id'], 'ADMIN_DELETE', 'exam_rooms', (string) $id, null, $request->ip);
        Response::json(['ok' => true]);
    }

    // ---- Rooms of an exam cycle -------------------------------------------------------------

    private static function cycleId(Request $request): int
    {
        return Validator::validate(['cycle_id' => $request->input('cycle_id')], ['cycle_id' => ['required', 'int', 'min:1']])['cycle_id'];
    }

    public function cycleRooms(Request $request): void
    {
        Auth::requireRole('EXAM_CELL');
        Response::json(RoomService::cycleRooms(self::cycleId($request)));
    }

    public function setCycleRooms(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $ids = $request->input('room_ids', []);
        if (!is_array($ids) || array_filter($ids, fn ($v) => !is_int($v) && !(is_string($v) && ctype_digit($v)))) {
            throw new HttpException(422, 'VALIDATION', 'Validation failed', ['room_ids' => 'Must be a list of rooms']);
        }
        $count = RoomService::setCycleRooms($cycleId, $ids);
        AuditService::log((int) $user['id'], 'DUTY_CYCLE_ROOMS', 'exam_cycles', (string) $cycleId, ['rooms' => $count], $request->ip);
        Response::json(['rooms' => $count]);
    }

    public function allot(Request $request): void
    {
        $user = Auth::requireRole('EXAM_CELL');
        $cycleId = self::cycleId($request);
        $mode = (string) $request->input('mode', 'all') === 'empty' ? 'empty' : 'all';
        $dryRun = in_array($request->input('dry_run', false), [true, 'true', 1, '1'], true);
        $result = RoomService::allot($cycleId, $mode, $dryRun);
        if (!$dryRun) {
            $roster = DutyService::roster($cycleId);
            AuditService::log((int) $user['id'], 'DUTY_SEATING_AUTO', 'duty_rosters', (string) $roster['id'],
                ['cycle_id' => $cycleId, 'mode' => $mode, 'sessions' => $result['allotted'], 'rooms' => $result['rooms'], 'unseated' => $result['unseated']], $request->ip);
        }
        Response::json($result);
    }
}

<?php

declare(strict_types=1);

use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\ConsolidatedController;
use App\Controllers\DashboardController;
use App\Controllers\DateSheetController;
use App\Controllers\DutyController;
use App\Controllers\EntryController;
use App\Controllers\MetaController;
use App\Controllers\PageController;
use App\Controllers\RoomController;
use App\Controllers\SeatPlanController;
use App\Controllers\ProgramSheetController;
use App\Controllers\StaffController;
use App\Controllers\UploadController;
use App\Core\Db;
use App\Core\Response;

/** @var App\Core\Router $router */

// ---- Health -----------------------------------------------------------
$router->get('/api/health', function () {
    try {
        Db::conn()->query('SELECT 1');
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'ok']);
    } catch (\Throwable $e) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'error']);
    }
    exit;
});

// ---- Auth ---------------------------------------------------------------
$router->post('/api/auth/login', [AuthController::class, 'login']);
$router->post('/api/auth/logout', [AuthController::class, 'logout']);
$router->get('/api/auth/me', [AuthController::class, 'me']);
$router->post('/api/auth/change-password', [AuthController::class, 'changePassword']);

// ---- Meta / dashboard ---------------------------------------------------
$router->get('/api/meta', [MetaController::class, 'index']);
$router->get('/api/dashboard/stats', [DashboardController::class, 'stats']);

// ---- Entries (static paths before the {id} wildcard) ---------------------
$router->get('/api/entries/template', [UploadController::class, 'template']);
$router->post('/api/entries/bulk-upload', [UploadController::class, 'bulkUpload']);
$router->post('/api/entries/check-clash', [EntryController::class, 'checkClash']);
$router->get('/api/entries', [EntryController::class, 'index']);
$router->post('/api/entries', [EntryController::class, 'create']);
$router->put('/api/entries/{id}', [EntryController::class, 'update']);
$router->delete('/api/entries/{id}', [EntryController::class, 'destroy']);
$router->get('/api/entries/{id}', [EntryController::class, 'show']);

// ---- Date sheets ----------------------------------------------------------
$router->get('/api/datesheets/pdf', [DateSheetController::class, 'pdf']);
$router->get('/api/datesheets/dates', [DateSheetController::class, 'dates']);
$router->get('/api/datesheets/date-pdf', [DateSheetController::class, 'datePdf']);
$router->get('/api/datesheets/program-summary', [ProgramSheetController::class, 'summary']);
$router->get('/api/datesheets/program-pdf', [ProgramSheetController::class, 'pdf']);
$router->get('/api/datesheets', [DateSheetController::class, 'index']);

// ---- Consolidated (EXAM_CELL) --------------------------------------------
$router->get('/api/consolidated/excel', [ConsolidatedController::class, 'excel']);
$router->get('/api/consolidated/pdf', [ConsolidatedController::class, 'pdf']);
$router->get('/api/consolidated/zip', [ConsolidatedController::class, 'zip']);
$router->get('/api/consolidated/semester-pdf', [ConsolidatedController::class, 'semesterPdf']);
$router->get('/api/consolidated', [ConsolidatedController::class, 'index']);

// ---- Admin: master data (EXAM_CELL) --------------------------------------
$router->get('/api/admin/departments', [AdminController::class, 'listDepartments']);
$router->get('/api/admin/departments/template', [AdminController::class, 'departmentsTemplate']);
$router->post('/api/admin/departments/import', [AdminController::class, 'importDepartments']);
$router->post('/api/admin/departments', [AdminController::class, 'createDepartment']);
$router->put('/api/admin/departments/{id}', [AdminController::class, 'updateDepartment']);
$router->delete('/api/admin/departments/{id}', [AdminController::class, 'deleteDepartment']);

$router->get('/api/admin/programs', [AdminController::class, 'listPrograms']);
$router->get('/api/admin/programs/template', [AdminController::class, 'programsTemplate']);
$router->post('/api/admin/programs/import', [AdminController::class, 'importPrograms']);
$router->post('/api/admin/programs', [AdminController::class, 'createProgram']);
$router->put('/api/admin/programs/{id}', [AdminController::class, 'updateProgram']);
$router->delete('/api/admin/programs/{id}', [AdminController::class, 'deleteProgram']);

$router->get('/api/admin/subject-types', [AdminController::class, 'listSubjectTypes']);

$router->get('/api/admin/time-slots', [AdminController::class, 'listTimeSlots']);
$router->post('/api/admin/time-slots', [AdminController::class, 'createTimeSlot']);
$router->put('/api/admin/time-slots/{id}', [AdminController::class, 'updateTimeSlot']);
$router->delete('/api/admin/time-slots/{id}', [AdminController::class, 'deleteTimeSlot']);

$router->get('/api/admin/sessions', [AdminController::class, 'listSessions']);
$router->post('/api/admin/sessions', [AdminController::class, 'createSession']);
$router->put('/api/admin/sessions/{id}', [AdminController::class, 'updateSession']);
$router->delete('/api/admin/sessions/{id}', [AdminController::class, 'deleteSession']);

$router->get('/api/admin/cycles', [AdminController::class, 'listCycles']);
$router->post('/api/admin/cycles', [AdminController::class, 'createCycle']);
$router->put('/api/admin/cycles/{id}', [AdminController::class, 'updateCycle']);
$router->patch('/api/admin/cycles/{id}/status', [AdminController::class, 'setCycleStatus']);
$router->get('/api/admin/cycles/{id}/access', [AdminController::class, 'listCycleAccess']);
$router->put('/api/admin/cycles/{id}/access/{deptId}', [AdminController::class, 'grantCycleAccess']);
$router->delete('/api/admin/cycles/{id}/access/{deptId}', [AdminController::class, 'revokeCycleAccess']);

$router->get('/api/admin/users', [AdminController::class, 'listUsers']);
$router->get('/api/admin/users/template', [AdminController::class, 'usersTemplate']);
$router->post('/api/admin/users/import', [AdminController::class, 'importUsers']);
$router->post('/api/admin/users', [AdminController::class, 'createUser']);
$router->put('/api/admin/users/{id}', [AdminController::class, 'updateUser']);
$router->post('/api/admin/users/{id}/reset-password', [AdminController::class, 'resetUserPassword']);

$router->get('/api/admin/branding', [AdminController::class, 'getBranding']);
$router->put('/api/admin/branding', [AdminController::class, 'updateBranding']);
$router->post('/api/admin/branding/logo', [AdminController::class, 'uploadLogo']);
$router->post('/api/admin/branding/signature', [AdminController::class, 'uploadSignature']);
$router->get('/api/admin/branding/logo', [AdminController::class, 'logoImage']);
$router->get('/api/admin/branding/signature', [AdminController::class, 'signatureImage']);
$router->delete('/api/admin/branding/logo', [AdminController::class, 'deleteLogo']);
$router->delete('/api/admin/branding/signature', [AdminController::class, 'deleteSignature']);

$router->get('/api/admin/audit-logs', [AdminController::class, 'auditLogs']);

// ---- Admin: duty staff pool (EXAM_CELL) ------------------------------------
$router->get('/api/admin/staff', [StaffController::class, 'index']);
$router->get('/api/admin/staff/template', [StaffController::class, 'template']);
$router->post('/api/admin/staff/import', [StaffController::class, 'import']);
$router->post('/api/admin/staff', [StaffController::class, 'create']);
$router->put('/api/admin/staff/{id}', [StaffController::class, 'update']);
$router->delete('/api/admin/staff/{id}', [StaffController::class, 'destroy']);

// Rooms & seating capacity (EXAM_CELL)
$router->get('/api/admin/rooms', [RoomController::class, 'index']);
$router->get('/api/admin/rooms/template', [RoomController::class, 'template']);
$router->post('/api/admin/rooms/import', [RoomController::class, 'import']);
$router->post('/api/admin/rooms', [RoomController::class, 'create']);
$router->put('/api/admin/rooms/{id}', [RoomController::class, 'update']);
$router->delete('/api/admin/rooms/{id}', [RoomController::class, 'destroy']);

// ---- Invigilation duties (EXAM_CELL; static paths before the {id} wildcards) ----
$router->get('/api/duties', [DutyController::class, 'index']);
$router->put('/api/duties/settings', [DutyController::class, 'updateSettings']);
$router->post('/api/duties/generate', [DutyController::class, 'generate']);
$router->patch('/api/duties/status', [DutyController::class, 'setStatus']);
$router->put('/api/duties/slots', [DutyController::class, 'setSlotOverride']);
$router->get('/api/duties/seating/template', [DutyController::class, 'seatingTemplate']);
$router->post('/api/duties/seating/import', [DutyController::class, 'importSeating']);
$router->put('/api/duties/seating', [DutyController::class, 'setSeating']);
$router->get('/api/duties/rooms', [RoomController::class, 'cycleRooms']);
$router->put('/api/duties/rooms', [RoomController::class, 'setCycleRooms']);
$router->post('/api/duties/seating/auto', [RoomController::class, 'allot']);
$router->get('/api/duties/rolls', [SeatPlanController::class, 'rolls']);
$router->get('/api/duties/rolls/template', [SeatPlanController::class, 'rollsTemplate']);
$router->post('/api/duties/rolls/import', [SeatPlanController::class, 'importRolls']);
$router->delete('/api/duties/rolls', [SeatPlanController::class, 'clearRolls']);
$router->get('/api/duties/seat-plan-pdf', [SeatPlanController::class, 'pdf']);
$router->get('/api/duties/session-capacity-excel', [SeatPlanController::class, 'capacityExcel']);
$router->get('/api/duties/candidates', [DutyController::class, 'candidates']);
$router->get('/api/duties/excel', [DutyController::class, 'excel']);
$router->get('/api/duties/chart-pdf', [DutyController::class, 'chartPdf']);
$router->get('/api/duties/attendance-pdf', [DutyController::class, 'attendancePdf']);
$router->get('/api/duties/centre-summary-pdf', [DutyController::class, 'centreSummaryPdf']);
$router->get('/api/duties/attendance-excel', [DutyController::class, 'attendanceExcel']);
$router->get('/api/duties/letters-pdf', [DutyController::class, 'lettersPdf']);
$router->post('/api/duties/letters/email', [DutyController::class, 'emailLetter']);
$router->get('/api/duties/remuneration-pdf', [DutyController::class, 'remunerationPdf']);
$router->post('/api/duties/remuneration/email', [DutyController::class, 'emailRemuneration']);
$router->put('/api/duties/centre-deputy', [DutyController::class, 'setCentreDeputy']);
$router->put('/api/duties/superintendent', [DutyController::class, 'setSuperintendent']);
$router->post('/api/duties/assignments/swap', [DutyController::class, 'swapAssignments']);
$router->post('/api/duties/assignments', [DutyController::class, 'addAssignment']);
$router->put('/api/duties/assignments/{id}', [DutyController::class, 'replaceAssignment']);
$router->delete('/api/duties/assignments/{id}', [DutyController::class, 'removeAssignment']);
$router->get('/api/duties/unavailability', [DutyController::class, 'listUnavailability']);
$router->post('/api/duties/unavailability', [DutyController::class, 'addUnavailability']);
$router->delete('/api/duties/unavailability/{id}', [DutyController::class, 'deleteUnavailability']);

// ---- Pages (server-rendered) --------------------------------------------
$router->get('/', [PageController::class, 'home']);
$router->get('/login', [PageController::class, 'login']);
$router->get('/change-password', [PageController::class, 'changePassword']);
$router->get('/dashboard', [PageController::class, 'dashboard']);
$router->get('/entries/new', [PageController::class, 'entryForm']);
$router->get('/entries/{id}/edit', [PageController::class, 'entryForm']);
$router->get('/datesheets/program', [PageController::class, 'programDatesheet']);
$router->get('/datesheets', [PageController::class, 'datesheets']);
$router->get('/consolidated', [PageController::class, 'consolidated']);
$router->get('/duties', [PageController::class, 'duties']);
$router->get('/admin', [PageController::class, 'admin']);
$router->get('/admin/{tab}', [PageController::class, 'admin']);
$router->get('/logout', [PageController::class, 'logout']);

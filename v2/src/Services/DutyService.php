<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\HttpException;
use PDO;

/**
 * Invigilation duty roster per exam cycle.
 *
 * Slots: every (exam_date, time_slot) that has at least one exam_entries row in the cycle.
 *
 * Teachers needed per slot:
 *  - Slot WITH a seating allotment (duty_rooms): every room / class gets per_room_small teachers,
 *    or per_room_large when it seats more than room_threshold students (defaults: 1, 2 above 35).
 *    The slot needs the sum over its rooms, and each invigilator is posted to a room.
 *  - Slot WITHOUT seating yet: max(min_per_slot, ceil(students / students_per_invigilator)), unless
 *    the Exam Cell stored an override. These duties have no room until seating is added.
 * Centres: each room belongs to an examination centre (building) - the seating's Centre column, or
 * else the first word of the room name ("DDE Room No. 02" -> DDE). Reserves per centre per session go
 * by its number of rooms (centreReserves): 1 room -> none, 2-4 rooms -> 1, more than 4 -> 2. A session
 * without seating counts as one centre and gets reserve_per_slot reserves. Reserves are never tied to
 * a room.
 * Deputy Superintendents (duty_centre_deputies): ONE person per centre for the whole cycle, assigned
 * by hand (setCentreDeputy). The Superintendent (duty_rosters.superintendent_staff_id): ONE person for
 * the whole examination (setSuperintendent). Both are excluded from every invigilator / reserve duty:
 * the rotation skips them, adding them by hand is refused, and appointing someone removes the
 * per-session duties they already had.
 *
 * Rotation (generate()): a least-recently-assigned cyclic queue. Slots are processed in date/time
 * order (rooms in seating order within a slot); each takes the first eligible staff from the front
 * of the queue and moves them to the back. Staff skipped because they were ineligible (on leave,
 * over the daily limit, at their cycle limit for their designation — set in Rotation settings,
 * defaults Assistant Professor 8, Associate Professor 6, Professor 4 — or own-department paper in the slot) keep their place at the front, so they
 * are first in line for the next slot they can take. That keeps duty counts even and the order
 * cyclic. The starting order puts staff with the fewest duties in earlier PUBLISHED rosters first,
 * so the rotation carries on across exam cycles instead of restarting.
 *
 * Auto-raise (setting, on by default): when an invigilator is still needed but everyone otherwise
 * free is at their designation limit, that limit is raised by one duty - Assistant Professor first,
 * then Associate Professor, then Professor - and the room is tried again. Raised limits hold for the
 * rest of that generation (saved as raised_* on the roster; reset on the next generation or when a
 * limit is edited). Reserves never raise limits.
 *
 * Manual assignments (added / replaced / swapped by hand) are kept when the roster is regenerated
 * and count towards their slot's (and room's) requirement. A PUBLISHED roster is read-only.
 */
class DutyService
{
    /** Roles of per-session duties (Deputy Superintendents are per centre, see setCentreDeputy). */
    public const ROLES = ['INVIGILATOR', 'RESERVE'];

    /** Printed name of a duty role. */
    public static function roleLabel(string $role, bool $short = false): string
    {
        return match ($role) {
            'RESERVE' => $short ? 'Reserve' : 'Reserve Invigilator',
            'DEPUTY' => $short ? 'Deputy Supdt.' : 'Deputy Superintendent',
            default => 'Invigilator',
        };
    }

    /** True when a staff_load row gets a duty letter: per-session duties, or a whole-exam role. */
    public static function hasLetter(array $person): bool
    {
        return $person['total'] > 0 || !empty($person['deputy_centre']) || !empty($person['is_superintendent']);
    }

    /** Where a duty (staff_load duty row) is: its room (with its floor), or "Centre: X" for reserves. */
    public static function dutyPlace(array $d): ?string
    {
        if (!empty($d['room'])) {
            return self::roomWithFloor((string) $d['room'], $d['floor'] ?? null, ', ');
        }
        return !empty($d['centre']) ? 'Centre: ' . $d['centre'] : null;
    }

    /** Centre name for rooms whose name does not start with a building, e.g. "Room 101". */
    public const MAIN_CENTRE = 'Main Centre';
    public const CENTRE_MAX = 60;

    public const SETTINGS_RULES = [
        'students_per_invigilator' => ['int', 'min:1', 'max:1000'],
        'min_per_slot' => ['int', 'min:0', 'max:500'],
        'reserve_per_slot' => ['int', 'min:0', 'max:100'],
        'max_reserve_per_person' => ['int', 'min:0', 'max:100'],
        'max_per_day' => ['int', 'min:1', 'max:10'],
        'max_duties_asst' => ['int', 'min:0', 'max:100'],
        'max_duties_assoc' => ['int', 'min:0', 'max:100'],
        'max_duties_prof' => ['int', 'min:0', 'max:100'],
        'auto_raise_caps' => ['bool'],
        'reserve_asst_assoc_only' => ['bool'],
        'room_threshold' => ['int', 'min:1', 'max:1000'],
        'per_room_small' => ['int', 'min:1', 'max:10'],
        'per_room_large' => ['int', 'min:1', 'max:10'],
        'exclude_own_department' => ['bool'],
        'reappear_centre' => ['string', 'max:60'],
        'reappear_with_regular' => ['bool'],
    ];

    /**
     * Roster column holding the most duties (invigilator + reserve) one person may get in an exam
     * cycle, by designation. Edited in Rotation settings (defaults 8 / 6 / 4); 0 means no limit.
     */
    public const CAP_COLUMNS = [
        'Assistant Professor' => 'max_duties_asst',
        'Associate Professor' => 'max_duties_assoc',
        'Professor' => 'max_duties_prof',
    ];

    /**
     * Extra duties the last generation added to each designation limit (auto-raise). The order is
     * the order limits are raised in when staff run out: Assistant, then Associate, then Professor.
     */
    public const RAISE_COLUMNS = [
        'Assistant Professor' => 'raised_asst',
        'Associate Professor' => 'raised_assoc',
        'Professor' => 'raised_prof',
    ];

    /** Designations that may be reserves when reserve_asst_assoc_only is on. */
    public const RESERVE_DESIGNATIONS = ['Assistant Professor', 'Associate Professor'];

    /** False when the roster keeps reserves to Assistant / Associate Professors and this person is neither. */
    public static function canBeReserve(?string $designation, array $roster): bool
    {
        return !($roster['reserve_asst_assoc_only'] ?? 1)
            || in_array(self::capDesignation($designation), self::RESERVE_DESIGNATIONS, true);
    }

    /** Where a re-appear duty is, on letters and exports. */
    public const REAPPEAR_PLACE = 'Re-appear Examination';

    public const ROOM_NAME_MAX = 60;
    public const ROOM_STUDENTS_MAX = 1000;

    // ---- Loading ------------------------------------------------------------------------

    public static function cycle(int $cycleId, ?PDO $pdo = null): array
    {
        $pdo ??= Db::conn();
        $stmt = $pdo->prepare('SELECT id, title, month_year, start_date, end_date, status FROM exam_cycles WHERE id = :id');
        $stmt->execute(['id' => $cycleId]);
        $cycle = $stmt->fetch();
        if (!$cycle) {
            throw new HttpException(404, 'NOT_FOUND', 'Exam cycle not found');
        }
        return $cycle;
    }

    /** The cycle's roster, created with default settings on first use. */
    public static function roster(int $cycleId, ?PDO $pdo = null, bool $forUpdate = false): array
    {
        $pdo ??= Db::conn();
        self::cycle($cycleId, $pdo);
        $pdo->prepare('INSERT IGNORE INTO duty_rosters (exam_cycle_id) VALUES (:c)')->execute(['c' => $cycleId]);
        $stmt = $pdo->prepare('SELECT * FROM duty_rosters WHERE exam_cycle_id = :c' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute(['c' => $cycleId]);
        return self::castRoster($stmt->fetch());
    }

    private static function rosterById(PDO $pdo, int $rosterId, bool $forUpdate = false): array
    {
        $stmt = $pdo->prepare('SELECT * FROM duty_rosters WHERE id = :id' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute(['id' => $rosterId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new HttpException(404, 'NOT_FOUND', 'Duty roster not found');
        }
        return self::castRoster($row);
    }

    private static function castRoster(array $r): array
    {
        foreach (['id', 'exam_cycle_id', 'students_per_invigilator', 'min_per_slot', 'reserve_per_slot', 'max_per_day',
            'max_duties_asst', 'max_duties_assoc', 'max_duties_prof', 'room_threshold', 'per_room_small', 'per_room_large', 'exclude_own_department'] as $k) {
            $r[$k] = (int) $r[$k];
        }
        $r['superintendent_staff_id'] = isset($r['superintendent_staff_id']) ? (int) $r['superintendent_staff_id'] : null; // migration 013
        // Columns from migration 011 (defaults until it has run).
        $r['auto_raise_caps'] = (int) ($r['auto_raise_caps'] ?? 1);
        $r['reserve_asst_assoc_only'] = (int) ($r['reserve_asst_assoc_only'] ?? 1); // migration 014
        $r['max_reserve_per_person'] = (int) ($r['max_reserve_per_person'] ?? 1);   // migration 015 (0 = no limit)
        $rc = trim((string) ($r['reappear_centre'] ?? ''));                              // migration 018
        $r['reappear_centre'] = $rc !== '' ? $rc : null;
        $r['reappear_with_regular'] = (int) ($r['reappear_with_regular'] ?? 0);           // migration 026
        $r['rotation_departments'] = self::parseDepartmentList($r['rotation_departments'] ?? null); // migration 021
        foreach (self::RAISE_COLUMNS as $col) {
            $r[$col] = (int) ($r[$col] ?? 0);
        }
        return $r;
    }

    /**
     * Rotation departments from the stored comma list: sorted unique ids (0 = staff with no
     * department), or null when no departments are chosen (every department is in the rotation).
     *
     * @return list<int>|null
     */
    public static function parseDepartmentList(mixed $raw): ?array
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }
        $ids = array_values(array_unique(array_map('intval', array_filter(explode(',', (string) $raw), fn ($v) => trim($v) !== ''))));
        sort($ids);
        return $ids ?: null;
    }

    /**
     * Validate the rotation_departments setting from the Duties page: null or [] = every department,
     * otherwise a list of department ids (0 = staff with no department). Returns the column value.
     */
    public static function rotationDepartmentsValue(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        if (!is_array($value)) {
            throw new HttpException(422, 'VALIDATION', 'Validation failed', ['rotation_departments' => 'Must be a list of departments']);
        }
        $ids = [];
        foreach ($value as $v) {
            if (!is_int($v) && !(is_string($v) && ctype_digit($v))) {
                throw new HttpException(422, 'VALIDATION', 'Validation failed', ['rotation_departments' => 'Must be a list of departments']);
            }
            $ids[(int) $v] = true;
        }
        $ids = array_keys($ids);
        sort($ids);
        $real = array_values(array_filter($ids, fn ($id) => $id > 0));
        if ($real) {
            $in = implode(',', array_fill(0, count($real), '?'));
            $stmt = Db::conn()->prepare("SELECT COUNT(*) FROM departments WHERE id IN ({$in})");
            $stmt->execute($real);
            if ((int) $stmt->fetchColumn() !== count($real)) {
                throw new HttpException(422, 'VALIDATION', 'Validation failed', ['rotation_departments' => 'Unknown department']);
            }
        }
        return implode(',', $ids);
    }

    private static function assertEditable(array $roster): void
    {
        if ($roster['status'] === 'PUBLISHED') {
            throw new HttpException(409, 'ROSTER_PUBLISHED', 'This duty roster is published. Unpublish it before making changes.');
        }
    }

    private static function key(string $date, int $slotId): string
    {
        return $date . '|' . $slotId;
    }

    /**
     * @return array<string,array> exam slots of the cycle keyed by "date|slotId", in date/time order.
     * REGULAR (default): the rotation's sessions. REAPPEAR: re-appear papers, held separately, whose
     * invigilators are assigned by hand only (see reappearSessions()).
     */
    public static function examSlots(int $cycleId, ?PDO $pdo = null, string $examType = 'REGULAR'): array
    {
        $pdo ??= Db::conn();
        $together = self::reappearWithRegular($cycleId, $pdo);
        if ($together && $examType === 'REAPPEAR') {
            return [];      // seated with the regular papers: part of the ordinary sessions
        }
        $stmt = $pdo->prepare(
            'SELECT e.exam_date, e.time_slot_id, t.label AS time_slot_label, t.start_time, t.end_time,
                    COUNT(*) AS paper_count, SUM(e.student_count) AS total_students,
                    GROUP_CONCAT(DISTINCT e.department_id) AS department_ids
             FROM exam_entries e JOIN time_slots t ON t.id = e.time_slot_id
             WHERE e.exam_cycle_id = :c AND (e.exam_type = :t OR ' . ($together ? '1' : '0') . ' = 1)
             GROUP BY e.exam_date, e.time_slot_id, t.label, t.start_time, t.end_time
             ORDER BY e.exam_date, t.start_time'
        );
        $stmt->execute(['c' => $cycleId, 't' => $examType === 'REAPPEAR' ? 'REAPPEAR' : 'REGULAR']);
        $out = [];
        foreach ($stmt->fetchAll() as $s) {
            $s['time_slot_id'] = (int) $s['time_slot_id'];
            $s['paper_count'] = (int) $s['paper_count'];
            $s['total_students'] = (int) $s['total_students'];
            $s['department_ids'] = array_map('intval', explode(',', (string) $s['department_ids']));
            $out[self::key($s['exam_date'], $s['time_slot_id'])] = $s;
        }
        return $out;
    }

    /** Are the re-appear students of this cycle seated along with the regular ones? (Duties > Seating) */
    public static function reappearWithRegular(int $cycleId, ?PDO $pdo = null): bool
    {
        $pdo ??= Db::conn();
        if (!self::hasColumn($pdo, 'duty_rosters', 'reappear_with_regular')) {
            return false;
        }
        $stmt = $pdo->prepare('SELECT reappear_with_regular FROM duty_rosters WHERE exam_cycle_id = :c');
        $stmt->execute(['c' => $cycleId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    /** Name in the seating of the students re-appearing in one paper: "M.Sc. Botany (Re-appear IBOT1C01)". */
    public static function reappearName(string $program, string $code): string
    {
        return trim($program) . ' (Re-appear ' . strtoupper(trim($code)) . ')';
    }

    /** @return array{0:string,1:string}|null programme and paper of a reappearName(); null for a regular programme */
    public static function reappearParts(string $name): ?array
    {
        return preg_match('/^(.+) \(Re-appear (.+)\)$/iu', trim($name), $m) ? [$m[1], strtoupper($m[2])] : null;
    }

    /** Invigilators for a slot without seating: max(minimum, ceil(students / ratio)). */
    public static function required(array $roster, int $students): int
    {
        return max($roster['min_per_slot'], (int) ceil($students / max(1, $roster['students_per_invigilator'])));
    }

    /**
     * Canonical designation for the duty cap, or null when no cap applies (other / blank designations).
     * Accepts common variants: "Asst. Prof.", "Assoc. Professor", "Professor & Head", "Prof.".
     */
    public static function capDesignation(?string $designation): ?string
    {
        $d = strtolower(trim((string) preg_replace('/[^a-z]+/i', ' ', (string) $designation)));
        if ($d === '') {
            return null;
        }
        if (preg_match('/\b(assistant|asst|asstt)\b/', $d) && preg_match('/\bprof/', $d)) {
            return 'Assistant Professor';
        }
        if (preg_match('/\b(associate|assoc)\b/', $d) && preg_match('/\bprof/', $d)) {
            return 'Associate Professor';
        }
        if (preg_match('/\bprof(essor)?\b/', $d) && !preg_match('/\b(visiting|guest|adjunct|emeritus)\b/', $d)) {
            return 'Professor';
        }
        return null;
    }

    /**
     * Duty cap for the cycle by designation (the roster's setting plus any auto-raise from the last
     * generation), or null for no cap.
     */
    public static function maxDuties(?string $designation, array $roster): ?int
    {
        $canon = self::capDesignation($designation);
        if ($canon === null) {
            return null;
        }
        $cap = (int) ($roster[self::CAP_COLUMNS[$canon]] ?? 0);
        return $cap > 0 ? $cap + (int) ($roster[self::RAISE_COLUMNS[$canon]] ?? 0) : null;
    }

    /** Teachers for one room / class of the seating allotment. */
    public static function roomTeachers(array $roster, int $students): int
    {
        return $students > $roster['room_threshold'] ? $roster['per_room_large'] : $roster['per_room_small'];
    }

    /** @return array<string,int> */
    private static function overrides(PDO $pdo, int $rosterId): array
    {
        $stmt = $pdo->prepare('SELECT exam_date, time_slot_id, required FROM duty_slot_overrides WHERE roster_id = :r');
        $stmt->execute(['r' => $rosterId]);
        $out = [];
        foreach ($stmt->fetchAll() as $o) {
            $out[self::key($o['exam_date'], (int) $o['time_slot_id'])] = (int) $o['required'];
        }
        return $out;
    }

    /**
     * The centre a room belongs to: the given centre, else the first word of the room name
     * ("DDE Room No. 02" -> "DDE", "Aryabhatta T-331" -> "Aryabhatta"); names starting with a
     * generic word or a number ("Room 101", "101") go to MAIN_CENTRE.
     */
    public static function centreOf(string $room, ?string $explicit = null): string
    {
        $explicit = trim((string) preg_replace('/\s+/u', ' ', (string) $explicit));
        if ($explicit !== '') {
            return mb_substr($explicit, 0, self::CENTRE_MAX);
        }
        $first = (string) strtok(trim($room), ' ');
        if ($first === '' || preg_match('/^(room|rm|hall|lab|class|classroom|block|no\.?|\d.*)$/i', $first)) {
            return self::MAIN_CENTRE;
        }
        return $first;
    }

    /** Centres in use in one slot, in seating order; [null] (one unnamed centre) when it has no seating. */
    private static function slotCentres(array $slotRooms): array
    {
        $names = array_values(array_unique(array_column($slotRooms, 'centre')));
        return $names ?: [null];
    }

    /**
     * Reserves of one slot grouped by centre, with what each centre needs, plus the centre's Deputy
     * Superintendent (whole cycle). Reserves with no (or a no longer used) centre are shown under the
     * first centre still short.
     */
    /**
     * Reserves one centre needs in one session, by its rooms: 1 room -> 0, 2 to 4 rooms -> 1, more than
     * 4 -> 2. $rooms = 0 means the session has no seating yet: the Rotation-settings number applies.
     */
    public static function centreReserves(int $rooms, array $roster): int
    {
        return match (true) {
            $rooms === 0 => (int) $roster['reserve_per_slot'],
            $rooms === 1 => 0,
            $rooms <= 4 => 1,
            default => 2,
        };
    }

    private static function centreDuties(array $names, array $slotRooms, array $reserves, array $roster, array $deputyMap): array
    {
        $out = [];
        foreach ($names as $n) {
            $rooms = array_values(array_filter($slotRooms, fn ($r) => $r['centre'] === $n));
            $out[] = ['centre' => $n, 'rooms' => count($rooms), 'students' => array_sum(array_column($rooms, 'students')),
                'deputy' => $n !== null ? ($deputyMap[$n] ?? null) : null,
                'reserve_required' => self::centreReserves(count($rooms), $roster), 'reserves' => []];
        }
        $loose = [];
        foreach ($reserves as $a) {
            $i = $a['centre'] !== null ? array_search($a['centre'], $names, true) : false;
            if ($i !== false) {
                $out[$i]['reserves'][] = $a;
            } else {
                $loose[] = $a;
            }
        }
        foreach ($loose as $a) {
            $target = 0;
            foreach ($out as $i => $c) {
                if (count($c['reserves']) < $c['reserve_required']) {
                    $target = $i;
                    break;
                }
            }
            $out[$target]['reserves'][] = $a;
        }
        foreach ($out as &$c) {
            $c['reserve_shortfall'] = max(0, $c['reserve_required'] - count($c['reserves']));
        }
        unset($c);
        return $out;
    }

    /** The roster's Superintendent (staff details), or null. */
    private static function superintendent(PDO $pdo, array $roster): ?array
    {
        if ($roster['superintendent_staff_id'] === null) {
            return null;
        }
        $stmt = $pdo->prepare(
            'SELECT s.id AS staff_id, s.employee_code, s.name, s.designation, s.email, s.phone, s.is_active,
                    d.name AS department_name, d.code AS department_code
             FROM staff s LEFT JOIN departments d ON d.id = s.department_id WHERE s.id = :id'
        );
        $stmt->execute(['id' => $roster['superintendent_staff_id']]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['staff_id'] = (int) $row['staff_id'];
        $row['is_active'] = (int) $row['is_active'];
        return $row;
    }

    /** @return array<int,string> staff_id => why they get no duties ("Superintendent" / "Deputy Superintendent (DDE)") */
    private static function excludedStaff(PDO $pdo, array $roster): array
    {
        $out = [];
        foreach (self::deputyMap($pdo, $roster['id']) as $centre => $d) {
            $out[$d['staff_id']] = "Deputy Superintendent ({$centre})";
        }
        if ($roster['superintendent_staff_id'] !== null) {
            $out[$roster['superintendent_staff_id']] = 'Superintendent';
        }
        return $out;
    }

    /** Centres used anywhere in the cycle's seating, in first-use order. */
    private static function cycleCentres(array $roomsByKey): array
    {
        $names = [];
        foreach ($roomsByKey as $rooms) {
            foreach ($rooms as $r) {
                $names[$r['centre']] = true;
            }
        }
        return array_keys($names);
    }

    /** @return array<string,array> centre => its Deputy Superintendent (staff details) */
    private static function deputyMap(PDO $pdo, int $rosterId): array
    {
        $stmt = $pdo->prepare(
            'SELECT c.centre, s.id AS staff_id, s.employee_code, s.name, s.designation, s.email, s.phone, s.is_active,
                    d.name AS department_name, d.code AS department_code
             FROM duty_centre_deputies c JOIN staff s ON s.id = c.staff_id
             LEFT JOIN departments d ON d.id = s.department_id
             WHERE c.roster_id = :r ORDER BY c.centre'
        );
        $stmt->execute(['r' => $rosterId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $row['staff_id'] = (int) $row['staff_id'];
            $row['is_active'] = (int) $row['is_active'];
            $out[$row['centre']] = $row;
        }
        return $out;
    }

    /** @return array<string,array<int,array{id:int,room:string,centre:string,students:int,course_codes:string[],programs:list<array{program:string,semester:int,students:?int}>}>> seating per "date|slotId", in seating order */
    private static function rooms(PDO $pdo, int $rosterId): array
    {
        $programs = self::hasProgramsColumn($pdo) ? 'programs' : 'NULL AS programs';
        $floor = self::hasColumn($pdo, 'duty_rooms', 'floor') ? 'floor' : 'NULL AS floor';
        $stmt = $pdo->prepare("SELECT id, exam_date, time_slot_id, room, centre, students, course_codes, {$programs}, {$floor} FROM duty_rooms WHERE roster_id = :r ORDER BY exam_date, time_slot_id, sort_order, id");
        $stmt->execute(['r' => $rosterId]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[self::key($r['exam_date'], (int) $r['time_slot_id'])][] = [
                'id' => (int) $r['id'], 'room' => $r['room'], 'students' => (int) $r['students'],
                'centre' => self::centreOf($r['room'], $r['centre']),
                'course_codes' => self::splitCodes((string) $r['course_codes']),
                'programs' => self::decodePrograms($r['programs']),
                'floor' => trim((string) $r['floor']),
            ];
        }
        return $out;
    }

    /** The overview with the saved seat map of each room (`seat_map`, migration 027); left out of overview() itself, as it is large. */
    public static function withSeatMaps(array $overview): array
    {
        $pdo = Db::conn();
        if (!self::hasColumn($pdo, 'duty_rooms', 'seat_map')) {
            return $overview;
        }
        $stmt = $pdo->prepare('SELECT id, seat_map FROM duty_rooms WHERE roster_id = :r AND seat_map IS NOT NULL');
        $stmt->execute(['r' => $overview['roster']['id']]);
        $maps = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($overview['slots'] as &$s) {
            foreach ($s['rooms'] as &$room) {
                $room['seat_map'] = isset($maps[$room['id']]) ? json_decode($maps[$room['id']], true) : null;
            }
            unset($room);
        }
        unset($s);
        return $overview;
    }

    /** True once migration 017 (duty_rooms.programs) has run. */
    private static function hasProgramsColumn(PDO $pdo): bool
    {
        return self::hasColumn($pdo, 'duty_rooms', 'programs');
    }

    /** True when $table has $column (columns added by later migrations). */
    private static function hasColumn(PDO $pdo, string $table, string $column): bool
    {
        static $has = [];
        $k = $table . '.' . $column;
        if (!isset($has[$k])) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c');
            $stmt->execute(['t' => $table, 'c' => $column]);
            $has[$k] = (int) $stmt->fetchColumn() > 0;
        }
        return $has[$k];
    }

    /** "T-331" + "3rd Floor PPPA Department" -> "T-331, 3rd Floor PPPA Department" (or just the room). */
    public static function roomWithFloor(string $room, ?string $floor, string $sep = ', '): string
    {
        $floor = trim((string) $floor);
        return $floor !== '' && $room !== '' ? $room . $sep . $floor : $room;
    }

    /** Where the cycle's re-appear papers are written: the roster's re-appear centre, or null if not set. */
    public static function reappearCentre(array $roster): ?string
    {
        return $roster['reappear_centre'] ?? null;
    }

    /** Programme name as a comparison key: case and spacing ignored. */
    public static function programKey(string $program, ?int $semester): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($program))) . '|' . (int) $semester;
    }

    /** @return list<array{program:string,semester:int,students:?int}> */
    public static function decodePrograms(?string $json): array
    {
        $list = $json !== null && $json !== '' ? json_decode($json, true) : null;
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $p) {
            if (is_array($p) && trim((string) ($p['program'] ?? '')) !== '') {
                $out[] = ['program' => trim((string) $p['program']), 'semester' => (int) ($p['semester'] ?? 0),
                    'students' => isset($p['students']) && $p['students'] !== null ? (int) $p['students'] : null];
            }
        }
        return $out;
    }

    /**
     * "Integrated B.Sc (Hons) M.Sc in Botany (Sem 1): 3; Bachelor of Arts(Hons)(Social Work) (Sem 1): 2"
     * -> [{program, semester, students}]. The student count is optional. Returns null when a part is not
     * in that form.
     *
     * @return list<array{program:string,semester:int,students:?int}>|null
     */
    public static function parsePrograms(string $raw): ?array
    {
        $out = [];
        foreach (preg_split('/[;\r\n]+/u', $raw) ?: [] as $part) {
            $part = trim((string) preg_replace('/\s+/u', ' ', $part));
            if ($part === '') {
                continue;
            }
            if (!preg_match('/^(.+?)\s*\(\s*sem(?:ester)?\.?\s*(\d{1,2})\s*\)\s*(?::\s*(\d+))?$/iu', $part, $m)) {
                return null;
            }
            $out[] = ['program' => trim($m[1]), 'semester' => (int) $m[2], 'students' => isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null];
        }
        return $out;
    }

    /** [{program, semester, students}] -> the text form parsePrograms() reads. */
    public static function formatPrograms(array $programs): string
    {
        return implode('; ', array_map(static fn ($p) => $p['program'] . ' (Sem ' . (int) $p['semester'] . ')'
            . ($p['students'] !== null ? ': ' . (int) $p['students'] : ''), $programs));
    }

    /**
     * "ucse0o001t,  IPHY1C02 ; IECO1C01 / IECO1C001T" -> ['UCSE0O001T', 'IPHY1C02', 'IECO1C01/IECO1C001T'].
     * Separated by comma, semicolon or new line only: the date sheet has combined old/new codes joined by "/".
     */
    public static function splitCodes(?string $raw): array
    {
        $codes = [];
        foreach (preg_split('/[,;\r\n]+/', strtoupper((string) $raw)) ?: [] as $code) {
            $code = (string) preg_replace('/\s*\/\s*/', '/', trim((string) preg_replace('/\s+/', ' ', $code)));
            if ($code !== '') {
                $codes[] = $code;
            }
        }
        return array_values(array_unique($codes));
    }

    /**
     * Re-appear sessions keyed by "date|slotId": the examSlots('REAPPEAR') fields plus weekday,
     * papers [{course_code, course_name, program, semester, department_code, students}] and
     * courses [{code, name}] (for the duty letters).
     */
    public static function reappearSessions(int $cycleId, ?PDO $pdo = null): array
    {
        $pdo ??= Db::conn();
        $out = [];
        foreach (self::examSlots($cycleId, $pdo, 'REAPPEAR') as $k => $s) {
            $out[$k] = $s + ['weekday' => weekday_of($s['exam_date']), 'papers' => [], 'courses' => [], 'reappear' => true];
        }
        $stmt = $pdo->prepare(
            "SELECT e.exam_date, e.time_slot_id, e.course_code, e.course_name, e.semester, e.student_count,
                    p.name AS program, d.code AS department_code
             FROM exam_entries e JOIN programs p ON p.id = e.program_id JOIN departments d ON d.id = e.department_id
             WHERE e.exam_cycle_id = :c AND e.exam_type = 'REAPPEAR'
             ORDER BY e.exam_date, e.time_slot_id, e.course_code, p.name, e.semester"
        );
        $stmt->execute(['c' => $cycleId]);
        foreach ($stmt->fetchAll() as $e) {
            $k = self::key($e['exam_date'], (int) $e['time_slot_id']);
            if (!isset($out[$k])) {
                continue;
            }
            $out[$k]['papers'][] = ['course_code' => $e['course_code'], 'course_name' => $e['course_name'], 'program' => $e['program'],
                'semester' => (int) $e['semester'], 'department_code' => $e['department_code'], 'students' => (int) $e['student_count']];
            $code = strtoupper($e['course_code']);
            if (!in_array($code, array_column($out[$k]['courses'], 'code'), true)) {
                $out[$k]['courses'][] = ['code' => $code, 'name' => $e['course_name']];
            }
        }
        return $out;
    }

    /** @return array{papers:int, students:int} re-appear papers on the date sheet of the cycle */
    private static function reappearCount(int $cycleId, PDO $pdo): array
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) AS papers, COALESCE(SUM(student_count), 0) AS students FROM exam_entries WHERE exam_cycle_id = :c AND exam_type = 'REAPPEAR'");
        $stmt->execute(['c' => $cycleId]);
        return array_map('intval', $stmt->fetch());
    }

    /** True once migration 016 (duty_assignments.is_reappear) has run. */
    private static function hasReappearColumn(PDO $pdo): bool
    {
        static $has = null;
        return $has ??= (int) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
            AND table_name = 'duty_assignments' AND column_name = 'is_reappear'")->fetchColumn() > 0;
    }

    /**
     * @return array<string,array<string,array{name:string,groups:list<array{program:string,semester:int|null}>}>> course code -> name and
     *         the programme + semester groups sitting it (regular ones; re-appear only when the code has no regular paper), per "date|slotId"
     */
    private static function slotCourses(PDO $pdo, int $cycleId): array
    {
        $stmt = $pdo->prepare('SELECT e.exam_date, e.time_slot_id, e.course_code, e.course_name, e.semester, e.exam_type, p.name AS program
            FROM exam_entries e LEFT JOIN programs p ON p.id = e.program_id
            WHERE e.exam_cycle_id = :c ORDER BY e.exam_date, e.time_slot_id, e.course_code, e.course_name, e.semester, p.name');
        $stmt->execute(['c' => $cycleId]);
        $out = [];
        $reappear = [];
        $together = self::reappearWithRegular($cycleId, $pdo);
        foreach ($stmt->fetchAll() as $e) {
            $k = self::key($e['exam_date'], (int) $e['time_slot_id']);
            $code = strtoupper($e['course_code']);
            $out[$k][$code] ??= ['name' => (string) $e['course_name'], 'groups' => []];
            $group = ['program' => trim((string) ($e['program'] ?? '')), 'semester' => $e['semester'] !== null ? (int) $e['semester'] : null];
            if ($e['exam_type'] === 'REAPPEAR' && $together) {
                $out[$k][$code]['groups'][] = ['program' => self::reappearName($group['program'], $code)] + $group;
            } elseif ($e['exam_type'] === 'REAPPEAR') {
                if (!in_array($group, $reappear[$k][$code] ?? [], true)) {
                    $reappear[$k][$code][] = $group;
                }
            } elseif (!in_array($group, $out[$k][$code]['groups'], true)) {
                $out[$k][$code]['groups'][] = $group;
            }
        }
        foreach ($reappear as $k => $codes) {
            foreach ($codes as $code => $groups) {
                if (!$out[$k][$code]['groups']) {
                    $out[$k][$code]['groups'] = $groups;
                }
            }
        }
        return $out;
    }

    /**
     * [{code, name, groups}] for a room's codes; codes no longer on the date sheet for that slot are dropped.
     * When the seating names the programmes in the room, a shared code lists only those programmes
     * (all of them if none of its programmes is named, so a code is never left without one).
     */
    private static function roomCourses(array $room, array $courses): array
    {
        $inRoom = [];
        foreach ($room['programs'] ?? [] as $p) {
            $inRoom[self::programKey($p['program'], $p['semester'])] = true;
        }
        $out = [];
        foreach ($room['course_codes'] as $code) {
            if (isset($courses[$code])) {
                $c = ['code' => $code] + $courses[$code];
                if ($inRoom) {
                    $mine = array_values(array_filter($c['groups'], fn ($g) => isset($inRoom[self::programKey($g['program'], $g['semester'])])));
                    if ($mine) {
                        $c['groups'] = $mine;
                    }
                }
                $out[] = $c;
            }
        }
        return $out;
    }

    /**
     * "Programme (Sem 5): 25" lines of a room, from its seating programmes that have a count; [] if none.
     *
     * @return list<string>
     */
    public static function programCounts(array $programs): array
    {
        $out = [];
        foreach ($programs as $p) {
            if ($p['students'] !== null) {
                $out[] = $p['program'] . ($p['semester'] ? ' (Sem ' . (int) $p['semester'] . ')' : '') . ': ' . (int) $p['students'];
            }
        }
        return $out;
    }

    /**
     * One [code, name, programme, semester, students] line per programme + semester group (students = that
     * programme's students in the room, or '' when not known) of each course, by semester
     * (unknown last), then course code, then programme.
     */
    public static function courseLines(array $courses, array $programs = []): array
    {
        // Students of each programme + semester in the room (seating "Programmes" column), when known.
        $count = [];
        foreach ($programs as $p) {
            if ($p['students'] !== null) {
                $count[self::programKey($p['program'], $p['semester'])] = (int) $p['students'];
            }
        }
        $lines = [];
        foreach ($courses as $c) {
            foreach (($c['groups'] ?? []) ?: [['program' => '', 'semester' => null]] as $g) {
                $n = $g['students'] ?? ($count[self::programKey((string) $g['program'], $g['semester'])] ?? '');
                $lines[] = [(string) $c['code'], (string) ($c['name'] ?? ''), (string) $g['program'], $g['semester'] ?? '', $n];
            }
        }
        usort($lines, fn ($a, $b) => [$a[3] === '' ? PHP_INT_MAX : (int) $a[3], $a[0], $a[2]] <=> [$b[3] === '' ? PHP_INT_MAX : (int) $b[3], $b[0], $b[2]]);
        return $lines;
    }

    private static function assignments(PDO $pdo, int $rosterId): array
    {
        $stmt = $pdo->prepare(
            'SELECT a.id, a.exam_date, a.time_slot_id, a.room_id, a.centre, a.staff_id, a.role, a.is_manual,
                    ' . (self::hasReappearColumn($pdo) ? 'a.is_reappear' : '0 AS is_reappear') . ',
                    r.room AS room_name, ' . (self::hasColumn($pdo, 'duty_rooms', 'floor') ? 'r.floor' : 'NULL') . ' AS room_floor,
                    s.employee_code, s.name, s.designation, s.email, s.phone, s.department_id, s.is_active,
                    d.name AS department_name, d.code AS department_code
             FROM duty_assignments a
             JOIN staff s ON s.id = a.staff_id
             LEFT JOIN duty_rooms r ON r.id = a.room_id
             LEFT JOIN departments d ON d.id = s.department_id
             WHERE a.roster_id = :roster
             ORDER BY a.exam_date, a.time_slot_id, a.role, s.name'
        );
        $stmt->execute(['roster' => $rosterId]);
        return array_map(static function (array $a): array {
            foreach (['id', 'time_slot_id', 'staff_id', 'is_manual', 'is_reappear', 'is_active'] as $k) {
                $a[$k] = (int) $a[$k];
            }
            $a['room_id'] = $a['room_id'] !== null ? (int) $a['room_id'] : null;
            $a['department_id'] = $a['department_id'] !== null ? (int) $a['department_id'] : null;
            return $a;
        }, $stmt->fetchAll());
    }

    /** @return array<int,array<int,array{from:string,to:string,slot:?int}>> unavailability per staff id overlapping [from, to] */
    private static function unavailabilityMap(PDO $pdo, string $from, string $to): array
    {
        $stmt = $pdo->prepare('SELECT staff_id, date_from, date_to, time_slot_id FROM staff_unavailability WHERE date_to >= :f AND date_from <= :t');
        $stmt->execute(['f' => $from, 't' => $to]);
        $map = [];
        foreach ($stmt->fetchAll() as $u) {
            $map[(int) $u['staff_id']][] = [
                'from' => $u['date_from'], 'to' => $u['date_to'],
                'slot' => $u['time_slot_id'] !== null ? (int) $u['time_slot_id'] : null,
            ];
        }
        return $map;
    }

    private static function isUnavailable(array $map, int $staffId, string $date, int $slotId): bool
    {
        foreach ($map[$staffId] ?? [] as $u) {
            if ($date >= $u['from'] && $date <= $u['to'] && ($u['slot'] === null || $u['slot'] === $slotId)) {
                return true;
            }
        }
        return false;
    }

    // ---- Overview ---------------------------------------------------------------------------

    /** Full roster state for the Duties page and the exports. */
    public static function overview(int $cycleId): array
    {
        $pdo = Db::conn();
        $cycle = self::cycle($cycleId, $pdo);
        $roster = self::roster($cycleId, $pdo);
        $slots = self::examSlots($cycleId, $pdo);
        $overrides = self::overrides($pdo, $roster['id']);
        $roomsByKey = self::rooms($pdo, $roster['id']);
        $assignments = self::assignments($pdo, $roster['id']);
        $courses = self::slotCourses($pdo, $cycleId);
        $deputyMap = self::deputyMap($pdo, $roster['id']);
        $reappear = self::reappearSessions($cycleId, $pdo);
        $centreSessions = []; // centre => [{exam_date, weekday, time_slot_label, start_time, rooms, students}]
        $roomById = [];

        $byKey = [];
        $orphans = [];
        $reappearBy = [];
        $reappearKept = 0;
        foreach ($assignments as $a) {
            $k = self::key($a['exam_date'], $a['time_slot_id']);
            if ($a['is_reappear']) {
                if (isset($reappear[$k])) {
                    $reappearBy[$k][] = $a;
                } elseif ($roster['reappear_with_regular'] && isset($slots[$k])) {
                    $reappearKept++;    // assigned by hand before re-appear was put along with regular
                } else {
                    $orphans[] = $a;
                }
            } elseif (isset($slots[$k])) {
                $byKey[$k][] = $a;
            } else {
                $orphans[] = $a;
            }
        }
        // Re-appear sessions: papers and hand-assigned invigilators (no rotation, no seating).
        $reCentre = self::reappearCentre($roster);
        $reappearOut = [];
        foreach ($reappear as $k => $s) {
            $reappearOut[] = $s + ['invigilators' => $reappearBy[$k] ?? [], 'centre' => $reCentre,
                'deputy' => $reCentre !== null ? ($deputyMap[$reCentre] ?? null) : null];
        }

        $outSlots = [];
        $totals = ['slots' => 0, 'slots_with_seating' => 0, 'rooms' => 0, 'centres' => 0, 'required' => 0, 'reserve_required' => 0,
            'assigned' => 0, 'shortfall' => 0, 'reserve_shortfall' => 0];
        foreach ($slots as $k => $s) {
            $inv = array_values(array_filter($byKey[$k] ?? [], fn ($a) => $a['role'] === 'INVIGILATOR'));
            $res = array_values(array_filter($byKey[$k] ?? [], fn ($a) => $a['role'] === 'RESERVE'));
            $slotRooms = $roomsByKey[$k] ?? [];
            $centres = self::centreDuties(self::slotCentres($slotRooms), $slotRooms, $res, $roster, $deputyMap);
            foreach ($centres as $c) {
                if ($c['centre'] !== null) {
                    $centreSessions[$c['centre']][] = ['exam_date' => $s['exam_date'], 'weekday' => weekday_of($s['exam_date']),
                        'time_slot_id' => $s['time_slot_id'], 'time_slot_label' => $s['time_slot_label'], 'start_time' => $s['start_time'],
                        'rooms' => $c['rooms'], 'students' => $c['students']];
                }
            }
            $computed = self::required($roster, $s['total_students']);
            $override = $overrides[$k] ?? null;

            $rooms = [];
            $unroomed = $inv;
            $roomShort = 0;
            if ($slotRooms) {
                $unroomed = array_values(array_filter($inv, fn ($a) => $a['room_id'] === null));
                foreach ($slotRooms as $r) {
                    $need = self::roomTeachers($roster, $r['students']);
                    $people = array_values(array_filter($inv, fn ($a) => $a['room_id'] === $r['id']));
                    $short = max(0, $need - count($people));
                    $roomShort += $short;
                    $r['courses'] = self::roomCourses($r, $courses[$k] ?? []);
                    $roomById[$r['id']] = $r;
                    $rooms[] = $r + ['required' => $need, 'invigilators' => $people, 'shortfall' => $short];
                }
                $required = array_sum(array_column($rooms, 'required'));
                // Invigilators without a room still cover the slot; they just need posting to a room.
                $shortfall = max(0, $roomShort - count($unroomed));
            } else {
                $required = $override ?? $computed;
                $shortfall = max(0, $required - count($inv));
            }

            $seated = array_sum(array_column($slotRooms, 'students'));
            $slot = $s + [
                'weekday' => weekday_of($s['exam_date']),
                'has_seating' => (bool) $slotRooms,
                'seated_students' => $seated,
                'rooms' => $rooms,
                'computed_required' => $computed,
                'override_required' => $slotRooms ? null : $override,
                'required' => $required,
                'reserve_required' => array_sum(array_column($centres, 'reserve_required')),
                'invigilators' => $inv,
                'unroomed' => $slotRooms ? $unroomed : [],
                'reserves' => $res,
                'centres' => $centres,
                'shortfall' => $shortfall,
                'reserve_shortfall' => array_sum(array_column($centres, 'reserve_shortfall')),
            ];
            $outSlots[] = $slot;
            $totals['slots']++;
            $totals['slots_with_seating'] += $slotRooms ? 1 : 0;
            $totals['rooms'] += count($slotRooms);
            $totals['required'] += $required;
            $totals['centres'] += $slotRooms ? count($centres) : 0;
            $totals['reserve_required'] += $slot['reserve_required'];
            $totals['assigned'] += count($inv) + count($res);
            $totals['shortfall'] += $slot['shortfall'];
            $totals['reserve_shortfall'] += $slot['reserve_shortfall'];
        }

        // Re-appear sessions belong to the re-appear centre: its deputy supervises them too.
        if ($reCentre !== null && $reappear) {
            foreach ($reappear as $s) {
                $centreSessions[$reCentre][] = ['exam_date' => $s['exam_date'], 'weekday' => weekday_of($s['exam_date']),
                    'time_slot_id' => $s['time_slot_id'], 'time_slot_label' => $s['time_slot_label'], 'start_time' => $s['start_time'],
                    'students' => (int) $s['total_students'], 'reappear' => true];
            }
            usort($centreSessions[$reCentre], fn ($a, $b) => [$a['exam_date'], $a['start_time'], !empty($a['reappear'])]
                <=> [$b['exam_date'], $b['start_time'], !empty($b['reappear'])]);
        }

        // Deputy Superintendents: one per centre for the whole cycle (centres from the seating and the
        // re-appear centre, plus any centre that still has a deputy but is no longer used, so it can be removed).
        $centreList = [];
        $centreNames = self::cycleCentres($roomsByKey);
        if ($reCentre !== null && $reappear) {
            $centreNames[] = $reCentre;
        }
        foreach (array_unique(array_merge($centreNames, array_keys($deputyMap))) as $centre) {
            $sessions = $centreSessions[$centre] ?? [];
            $centreList[] = [
                'centre' => $centre, 'in_use' => (bool) $sessions, 'sessions' => count($sessions),
                'days' => count(array_unique(array_column($sessions, 'exam_date'))),
                'first_date' => $sessions ? $sessions[0]['exam_date'] : null,
                'last_date' => $sessions ? $sessions[count($sessions) - 1]['exam_date'] : null,
                'deputy' => $deputyMap[$centre] ?? null,
            ];
        }
        $totals['deputy_required'] = count(array_filter($centreList, fn ($c) => $c['in_use']));
        $totals['deputy_shortfall'] = count(array_filter($centreList, fn ($c) => $c['in_use'] && $c['deputy'] === null));
        $deputyOf = [];
        foreach ($deputyMap as $centre => $d) {
            $deputyOf[$d['staff_id']] = $centre;
        }
        $supdt = self::superintendent($pdo, $roster);
        $supdtId = $supdt['staff_id'] ?? null;
        $allSessions = array_map(fn ($sl) => ['exam_date' => $sl['exam_date'], 'weekday' => weekday_of($sl['exam_date']),
            'time_slot_id' => $sl['time_slot_id'], 'time_slot_label' => $sl['time_slot_label'], 'start_time' => $sl['start_time']], array_values($slots));

        // Duty load per staff member: every active staff (zero rows included) plus anyone inactive who still has duties.
        $staffRows = $pdo->query(
            'SELECT s.id, s.employee_code, s.name, s.designation, s.email, s.phone, s.department_id, s.is_active,
                    d.name AS department_name
             FROM staff s LEFT JOIN departments d ON d.id = s.department_id
             ORDER BY d.name IS NULL, d.name, s.name'
        )->fetchAll();
        // Departments that have active staff, for the optional "departments in the rotation" setting.
        $deptOptions = [];
        foreach ($staffRows as $s) {
            if (!(int) $s['is_active']) {
                continue;
            }
            $did = $s['department_id'] !== null ? (int) $s['department_id'] : 0;
            $deptOptions[$did] ??= ['id' => $did, 'name' => $did ? (string) $s['department_name'] : 'No department', 'staff' => 0];
            $deptOptions[$did]['staff']++;
        }
        $load = [];
        foreach ($staffRows as $s) {
            $load[(int) $s['id']] = [
                'staff_id' => (int) $s['id'], 'employee_code' => $s['employee_code'], 'name' => $s['name'],
                'designation' => $s['designation'], 'email' => $s['email'], 'phone' => $s['phone'],
                'department_name' => $s['department_name'], 'is_active' => (int) $s['is_active'],
                'max_duties' => self::maxDuties($s['designation'], $roster),
                // In the departments chosen in Rotation settings (0 = no department; none chosen = everyone).
                'in_rotation' => $roster['rotation_departments'] === null || in_array((int) ($s['department_id'] ?? 0), $roster['rotation_departments'], true),
                'invigilator' => 0, 'reserve' => 0, 'total' => 0, 'duties' => [],
                'deputy_centre' => $deputyOf[(int) $s['id']] ?? null,
                'is_superintendent' => (int) $s['id'] === $supdtId,
                'superintendent_sessions' => (int) $s['id'] === $supdtId ? $allSessions : [],
                'deputy_sessions' => isset($deputyOf[(int) $s['id']]) ? ($centreSessions[$deputyOf[(int) $s['id']]] ?? []) : [],
            ];
        }
        foreach ($assignments as $a) {
            $k = self::key($a['exam_date'], $a['time_slot_id']);
            $sess = $a['is_reappear'] ? ($reappear[$k] ?? null) : ($slots[$k] ?? null);
            if ($sess === null || !isset($load[$a['staff_id']])) {
                continue;
            }
            $l = &$load[$a['staff_id']];
            $l[$a['role'] === 'RESERVE' ? 'reserve' : 'invigilator']++;
            $l['total']++;
            $l['duties'][] = [
                'assignment_id' => $a['id'], 'exam_date' => $a['exam_date'], 'weekday' => weekday_of($a['exam_date']),
                'time_slot_id' => $a['time_slot_id'], 'time_slot_label' => $sess['time_slot_label'],
                'start_time' => $sess['start_time'], 'end_time' => $sess['end_time'], 'role' => $a['role'],
                'room' => $a['is_reappear'] ? self::REAPPEAR_PLACE . ($reCentre !== null ? ' (Centre: ' . $reCentre . ')' : '') : $a['room_name'],
                'floor' => $a['is_reappear'] ? null : ($a['room_floor'] ?? null),
                'centre' => $a['is_reappear'] ? $reCentre : ($a['role'] === 'INVIGILATOR' ? null : $a['centre']),
                'courses' => $a['is_reappear'] ? $sess['courses'] : ($a['room_id'] !== null ? ($roomById[$a['room_id']]['courses'] ?? []) : []),
                'room_students' => !$a['is_reappear'] && $a['room_id'] !== null ? ($roomById[$a['room_id']]['students'] ?? null) : null,
                'room_programs' => !$a['is_reappear'] && $a['room_id'] !== null ? ($roomById[$a['room_id']]['programs'] ?? []) : [],
                'reappear' => (bool) $a['is_reappear'],
            ];
            unset($l);
        }
        $load = array_values(array_filter($load, fn ($l) => $l['is_active'] || $l['total'] > 0 || $l['deputy_centre'] !== null || $l['is_superintendent']));
        foreach ($load as &$l) {
            usort($l['duties'], fn ($a, $b) => ($a['exam_date'] . $a['start_time']) <=> ($b['exam_date'] . $b['start_time']));
        }
        unset($l);

        $active = array_filter($load, fn ($l) => $l['is_active']);
        // Superintendent and deputies are out of the rotation, so they don't count towards the load spread.
        $counts = array_map(fn ($l) => $l['total'], array_filter($active, fn ($l) => $l['deputy_centre'] === null && !$l['is_superintendent']));
        $totals['active_staff'] = count($active);
        $totals['staff_on_duty'] = count(array_filter($load, fn ($l) => $l['total'] > 0 || $l['deputy_centre'] !== null || $l['is_superintendent']));
        $totals['min_load'] = $counts ? min($counts) : 0;
        $totals['max_load'] = $counts ? max($counts) : 0;

        return [
            'cycle' => $cycle,
            'roster' => $roster,
            'slots' => $outSlots,
            'orphans' => $orphans,
            'reappear' => $reappearOut,
            'reappear_kept' => $reappearKept,
            'reappear_papers' => self::reappearCount($cycleId, $pdo),
            'staff_load' => $load,
            'centre_deputies' => $centreList,
            'superintendent' => $supdt,
            'totals' => $totals,
            'department_options' => array_values($deptOptions),
        ];
    }

    // ---- Settings / status / overrides --------------------------------------------------

    public static function updateSettings(int $cycleId, array $data): array
    {
        return Db::transaction(function (PDO $pdo) use ($cycleId, $data) {
            $roster = self::roster($cycleId, $pdo, true);
            self::assertEditable($roster);
            if (!$data) {
                throw new HttpException(400, 'BAD_REQUEST', 'No settings to update');
            }
            if (array_key_exists('reappear_with_regular', $data) && !self::hasColumn($pdo, 'duty_rosters', 'reappear_with_regular')) {
                throw new HttpException(409, 'MIGRATION_NEEDED', 'The database update for this setting has not run yet (migration 026). Restart the app container.');
            }
            $sets = implode(', ', array_map(fn ($f) => "{$f} = :{$f}", array_keys($data)));
            // A changed limit starts again without the previous generation's auto-raise.
            foreach (self::CAP_COLUMNS as $canon => $col) {
                if (array_key_exists($col, $data) && (int) $data[$col] !== $roster[$col]) {
                    $sets .= ', ' . self::RAISE_COLUMNS[$canon] . ' = 0';
                }
            }
            $pdo->prepare("UPDATE duty_rosters SET {$sets} WHERE id = :id")->execute($data + ['id' => $roster['id']]);
            return self::rosterById($pdo, $roster['id']);
        });
    }

    public static function setStatus(int $cycleId, string $status): array
    {
        return Db::transaction(function (PDO $pdo) use ($cycleId, $status) {
            $roster = self::roster($cycleId, $pdo, true);
            if ($status === 'PUBLISHED') {
                $count = $pdo->prepare('SELECT COUNT(*) AS c FROM duty_assignments WHERE roster_id = :r');
                $count->execute(['r' => $roster['id']]);
                if ((int) $count->fetch()['c'] === 0) {
                    throw new HttpException(422, 'ROSTER_EMPTY', 'Generate or add duties before publishing');
                }
            }
            $pdo->prepare('UPDATE duty_rosters SET status = :s, published_at = ' . ($status === 'PUBLISHED' ? 'NOW()' : 'NULL') . ' WHERE id = :id')
                ->execute(['s' => $status, 'id' => $roster['id']]);
            return self::rosterById($pdo, $roster['id']);
        });
    }

    /** Set (int) or clear (null) the invigilators-needed override for one slot without seating. */
    public static function setSlotOverride(int $cycleId, string $date, int $slotId, ?int $required): void
    {
        Db::transaction(function (PDO $pdo) use ($cycleId, $date, $slotId, $required) {
            $roster = self::roster($cycleId, $pdo, true);
            self::assertEditable($roster);
            self::slotOrFail($cycleId, $date, $slotId, $pdo);
            if ($required === null) {
                $pdo->prepare('DELETE FROM duty_slot_overrides WHERE roster_id = :r AND exam_date = :d AND time_slot_id = :s')
                    ->execute(['r' => $roster['id'], 'd' => $date, 's' => $slotId]);
                return;
            }
            $pdo->prepare(
                'INSERT INTO duty_slot_overrides (roster_id, exam_date, time_slot_id, required) VALUES (:r, :d, :s, :q)
                 ON DUPLICATE KEY UPDATE required = VALUES(required)'
            )->execute(['r' => $roster['id'], 'd' => $date, 's' => $slotId, 'q' => $required]);
        });
    }

    private static function slotOrFail(int $cycleId, string $date, int $slotId, PDO $pdo, bool $reappear = false): array
    {
        $slots = self::examSlots($cycleId, $pdo, $reappear ? 'REAPPEAR' : 'REGULAR');
        $slot = $slots[self::key($date, $slotId)] ?? null;
        if (!$slot) {
            throw new HttpException(422, 'NO_EXAMS_IN_SLOT', $reappear ? 'No re-appear papers are scheduled in this date and time slot'
                : 'No exams are scheduled in this date and time slot');
        }
        return $slot;
    }

    // ---- Seating allotment ---------------------------------------------------------------

    /**
     * Replace the seating of several slots at once (one transaction).
     * $seating: list of [exam_date, time_slot_id, rooms => [[room, students, ?course codes, ?centre, ?programmes], ...]].
     * Course codes are optional and must be papers of that date + session. Programmes ([{program, semester,
     * students}], see parsePrograms) say who sits in the room; null keeps a kept room's programmes as they
     * are (the Duties page does not edit them), [] clears them. Floor (string, '' clears) works the same way. An empty room list
     * clears that slot's seating. Rooms whose name is unchanged keep their id, so invigilators already
     * posted there stay posted; removed rooms release their invigilators (room_id -> NULL).
     *
     * @return array{slots:int, rooms:int}
     */
    public static function replaceSeating(int $cycleId, array $seating): array
    {
        return Db::transaction(function (PDO $pdo) use ($cycleId, $seating) {
            $roster = self::roster($cycleId, $pdo, true);
            self::assertEditable($roster);
            $slots = self::examSlots($cycleId, $pdo);
            $existing = self::rooms($pdo, $roster['id']);
            $courses = self::slotCourses($pdo, $cycleId);

            $ins = $pdo->prepare(
                'INSERT INTO duty_rooms (roster_id, exam_date, time_slot_id, room, centre, students, course_codes, sort_order)
                 VALUES (:r, :d, :s, :room, :centre, :students, :codes, :o)'
            );
            $upd = $pdo->prepare('UPDATE duty_rooms SET students = :students, course_codes = :codes, sort_order = :o, room = :room, centre = :centre WHERE id = :id');
            $del = $pdo->prepare('DELETE FROM duty_rooms WHERE id = :id');
            $setPrograms = self::hasProgramsColumn($pdo) ? $pdo->prepare('UPDATE duty_rooms SET programs = :p WHERE id = :id') : null;
            $setFloor = self::hasColumn($pdo, 'duty_rooms', 'floor') ? $pdo->prepare('UPDATE duty_rooms SET floor = :f WHERE id = :id') : null;
            $setMap = self::hasColumn($pdo, 'duty_rooms', 'seat_map') ? $pdo->prepare('UPDATE duty_rooms SET seat_map = :m WHERE id = :id') : null;
            $roomCount = 0;
            foreach ($seating as $entry) {
                $k = self::key($entry['exam_date'], (int) $entry['time_slot_id']);
                if (!isset($slots[$k])) {
                    throw new HttpException(422, 'NO_EXAMS_IN_SLOT', 'No exams are scheduled on ' . ddmmyyyy($entry['exam_date']) . ' in that session');
                }
                $current = [];
                foreach ($existing[$k] ?? [] as $r) {
                    $current[mb_strtolower($r['room'])] = $r['id'];
                }
                $keep = [];
                foreach (array_values($entry['rooms']) as $i => $spec) {
                    [$room, $students] = $spec;
                    $lk = mb_strtolower($room);
                    if (isset($keep[$lk])) {
                        throw new HttpException(422, 'VALIDATION', "Room \"{$room}\" is listed twice for " . ddmmyyyy($entry['exam_date']));
                    }
                    $codes = self::splitCodes($spec[2] ?? '');
                    $unknown = array_diff($codes, array_keys($courses[$k] ?? []));
                    if ($unknown) {
                        throw new HttpException(422, 'VALIDATION', 'No paper ' . implode(', ', $unknown) . ' on ' . ddmmyyyy($entry['exam_date']) . " in that session (room \"{$room}\")");
                    }
                    $codeText = $codes ? implode(', ', $codes) : null;
                    $centre = trim((string) preg_replace('/\s+/u', ' ', (string) ($spec[3] ?? '')));
                    $centre = $centre !== '' ? mb_substr($centre, 0, self::CENTRE_MAX) : null;
                    if ($codeText !== null && mb_strlen($codeText) > 1000) {
                        throw new HttpException(422, 'VALIDATION', "Too many course codes for room \"{$room}\"");
                    }
                    if (isset($current[$lk])) {
                        $upd->execute(['students' => $students, 'codes' => $codeText, 'o' => $i, 'room' => $room, 'centre' => $centre, 'id' => $current[$lk]]);
                        $keep[$lk] = $current[$lk];
                    } else {
                        $ins->execute(['r' => $roster['id'], 'd' => $entry['exam_date'], 's' => (int) $entry['time_slot_id'], 'room' => $room, 'centre' => $centre, 'students' => $students, 'codes' => $codeText, 'o' => $i]);
                        $keep[$lk] = (int) $pdo->lastInsertId();
                    }
                    $programs = $spec[4] ?? null;
                    if ($setPrograms && is_array($programs)) {
                        $setPrograms->execute(['p' => $programs ? json_encode(array_values($programs), JSON_UNESCAPED_UNICODE) : null, 'id' => $keep[$lk]]);
                    }
                    if ($setMap && isset($spec[6])) {
                        $setMap->execute(['m' => json_encode($spec[6], JSON_UNESCAPED_UNICODE), 'id' => $keep[$lk]]);
                    }
                    $floor = $spec[5] ?? null;
                    if ($setFloor && is_string($floor)) {
                        $floor = trim((string) preg_replace('/\s+/u', ' ', $floor));
                        $setFloor->execute(['f' => $floor !== '' ? mb_substr($floor, 0, 80) : null, 'id' => $keep[$lk]]);
                    }
                    $roomCount++;
                }
                foreach ($current as $lk => $id) {
                    if (!isset($keep[$lk])) {
                        $del->execute(['id' => $id]);
                    }
                }
            }
            return ['slots' => count($seating), 'rooms' => $roomCount];
        });
    }

    /** All seating of the cycle, for the template / round-trip export. */
    public static function seatingRows(int $cycleId): array
    {
        $pdo = Db::conn();
        $roster = self::roster($cycleId, $pdo);
        $stmt = $pdo->prepare(
            'SELECT r.exam_date, t.label AS time_slot_label, r.room, r.centre, r.students, r.course_codes, '
                . (self::hasProgramsColumn($pdo) ? 'r.programs' : 'NULL AS programs') . ', '
                . (self::hasColumn($pdo, 'duty_rooms', 'floor') ? 'r.floor' : 'NULL AS floor') . '
             FROM duty_rooms r JOIN time_slots t ON t.id = r.time_slot_id
             WHERE r.roster_id = :r ORDER BY r.exam_date, t.start_time, r.sort_order, r.id'
        );
        $stmt->execute(['r' => $roster['id']]);
        return $stmt->fetchAll();
    }

    // ---- Generation ---------------------------------------------------------------------

    /** @return array{slots:int, assigned:int, kept_manual:int, shortfall:int, short_slots:array} */
    public static function generate(int $cycleId, int $userId): array
    {
        return Db::transaction(function (PDO $pdo) use ($cycleId, $userId) {
            $roster = self::roster($cycleId, $pdo, true);
            self::assertEditable($roster);

            $slots = self::examSlots($cycleId, $pdo);
            if (!$slots) {
                throw new HttpException(422, 'NO_EXAMS', 'This exam cycle has no scheduled exams yet');
            }
            // Every generation starts from the limits in the settings; auto-raise builds up again below.
            $raised = array_fill_keys(array_keys(self::RAISE_COLUMNS), 0);
            foreach (self::RAISE_COLUMNS as $col) {
                $roster[$col] = 0;
            }
            $autoRaise = $roster['auto_raise_caps'] === 1;
            $staff = [];
            foreach ($pdo->query('SELECT id, employee_code, department_id, designation FROM staff WHERE is_active = 1')->fetchAll() as $s) {
                $staff[(int) $s['id']] = ['code' => $s['employee_code'], 'dept' => $s['department_id'] !== null ? (int) $s['department_id'] : null,
                    'canon' => self::capDesignation($s['designation']), 'cap' => self::maxDuties($s['designation'], $roster),
                    'reserve' => self::canBeReserve($s['designation'], $roster)];
            }
            if (!$staff) {
                throw new HttpException(422, 'NO_STAFF', 'Add staff in Admin > Duty Staff before generating duties');
            }
            // Optional: only staff of the departments chosen in Rotation settings (0 = no department).
            if ($roster['rotation_departments'] !== null) {
                $chosen = array_flip($roster['rotation_departments']);
                $staff = array_filter($staff, fn ($s) => isset($chosen[$s['dept'] ?? 0]));
                if (!$staff) {
                    throw new HttpException(422, 'NO_STAFF_IN_DEPARTMENTS', 'No active staff in the departments chosen in Rotation settings. Choose other departments or clear the choice.');
                }
            }
            // Superintendent and Deputy Superintendents are on duty every day: never in the rotation.
            foreach (array_keys(self::excludedStaff($pdo, $roster)) as $sid) {
                unset($staff[$sid]);
            }

            // Starting order: fewest duties in earlier published rosters first, then the longest since
            // their last duty, then employee code — so the rotation continues across cycles.
            $hist = $pdo->prepare(
                "SELECT a.staff_id, COUNT(*) AS c, MAX(a.exam_date) AS last_date
                 FROM duty_assignments a JOIN duty_rosters r ON r.id = a.roster_id
                 WHERE r.status = 'PUBLISHED' AND r.id <> :r GROUP BY a.staff_id"
            );
            $hist->execute(['r' => $roster['id']]);
            $history = [];
            foreach ($hist->fetchAll() as $h) {
                $history[(int) $h['staff_id']] = ['c' => (int) $h['c'], 'last' => (string) $h['last_date']];
            }
            $queue = array_keys($staff);
            usort($queue, static function (int $a, int $b) use ($history, $staff): int {
                $ha = $history[$a] ?? ['c' => 0, 'last' => ''];
                $hb = $history[$b] ?? ['c' => 0, 'last' => ''];
                return [$ha['c'], $ha['last']] <=> [$hb['c'], $hb['last']]
                    ?: strnatcasecmp($staff[$a]['code'], $staff[$b]['code']);
            });

            $dates = array_column($slots, 'exam_date');
            $unavailable = self::unavailabilityMap($pdo, min($dates), max($dates));
            $overrides = self::overrides($pdo, $roster['id']);
            $roomsByKey = self::rooms($pdo, $roster['id']);

            // Auto assignments are rebuilt; manual ones are kept unless their slot no longer has exams.
            $pdo->prepare('DELETE FROM duty_assignments WHERE roster_id = :r AND is_manual = 0'
                . (self::hasReappearColumn($pdo) ? ' AND is_reappear = 0' : ''))->execute(['r' => $roster['id']]);
            $reappearBusy = []; // slot key => staff ids on a re-appear duty then (kept, never regenerated)
            $manual = [];
            $dayCount = [];
            $totalCount = [];
            $reserveCount = []; // reserve duties per person in this cycle (limit: max_reserve_per_person)
            $reserveLimit = $roster['max_reserve_per_person'];
            foreach (self::assignments($pdo, $roster['id']) as $a) {
                $k = self::key($a['exam_date'], $a['time_slot_id']);
                if ($a['is_reappear']) {
                    // Hand-assigned re-appear duty: untouched, but it counts towards the person's limits.
                    $reappearBusy[$k][$a['staff_id']] = true;
                    $dayCount[$a['staff_id']][$a['exam_date']] = ($dayCount[$a['staff_id']][$a['exam_date']] ?? 0) + 1;
                    $totalCount[$a['staff_id']] = ($totalCount[$a['staff_id']] ?? 0) + 1;
                    continue;
                }
                if (!isset($slots[$k])) {
                    $pdo->prepare('DELETE FROM duty_assignments WHERE id = :id')->execute(['id' => $a['id']]);
                    continue;
                }
                $manual[$k][] = $a;
                $dayCount[$a['staff_id']][$a['exam_date']] = ($dayCount[$a['staff_id']][$a['exam_date']] ?? 0) + 1;
                $totalCount[$a['staff_id']] = ($totalCount[$a['staff_id']] ?? 0) + 1;
                if ($a['role'] === 'RESERVE') {
                    $reserveCount[$a['staff_id']] = ($reserveCount[$a['staff_id']] ?? 0) + 1;
                }
            }
            $keptManual = array_sum(array_map('count', $manual));

            $insert = $pdo->prepare(
                'INSERT INTO duty_assignments (roster_id, exam_date, time_slot_id, room_id, centre, staff_id, role, is_manual, created_by)
                 VALUES (:r, :d, :s, :room, :centre, :staff, :role, 0, :u)'
            );
            $postToRoom = $pdo->prepare('UPDATE duty_assignments SET room_id = :room WHERE id = :id');
            $postToCentre = $pdo->prepare('UPDATE duty_assignments SET centre = :c WHERE id = :id');
            $moveToBack = static function (array $queue, array $ids): array {
                if (!$ids) {
                    return $queue;
                }
                $flip = array_flip($ids);
                return array_merge(array_values(array_filter($queue, fn ($id) => !isset($flip[$id]))), $ids);
            };

            $assigned = 0;
            $shortfall = 0;
            $shortSlots = [];
            foreach ($slots as $k => $slot) {
                $date = $slot['exam_date'];
                $slotId = $slot['time_slot_id'];
                $slotDepts = array_flip($slot['department_ids']);
                $taken = $reappearBusy[$k] ?? [];
                $manualIds = [];
                foreach ($manual[$k] ?? [] as $a) {
                    $taken[$a['staff_id']] = true;
                    $manualIds[] = $a['staff_id'];
                }
                // Hand-assigned staff did a duty here too: they go to the back of the rotation.
                $queue = $moveToBack($queue, array_values(array_intersect($manualIds, $queue)));

                // Buckets to fill: one per room of the seating allotment, or one for the whole slot.
                $slotRooms = $roomsByKey[$k] ?? [];
                $manualInv = array_values(array_filter($manual[$k] ?? [], fn ($a) => $a['role'] === 'INVIGILATOR'));
                $buckets = [];
                if ($slotRooms) {
                    $roomIds = array_column($slotRooms, 'id');
                    $have = array_fill_keys($roomIds, 0);
                    $loose = [];
                    foreach ($manualInv as $a) {
                        if ($a['room_id'] !== null && isset($have[$a['room_id']])) {
                            $have[$a['room_id']]++;
                        } else {
                            $loose[] = $a;
                        }
                    }
                    foreach ($slotRooms as $r) {
                        $need = self::roomTeachers($roster, $r['students']) - $have[$r['id']];
                        // Hand-added invigilators without a room are posted to rooms that still need someone.
                        while ($need > 0 && $loose) {
                            $postToRoom->execute(['room' => $r['id'], 'id' => array_shift($loose)['id']]);
                            $need--;
                        }
                        $buckets[] = ['role' => 'INVIGILATOR', 'room' => $r, 'need' => max(0, $need)];
                    }
                } else {
                    $need = ($overrides[$k] ?? self::required($roster, $slot['total_students'])) - count($manualInv);
                    $buckets[] = ['role' => 'INVIGILATOR', 'room' => null, 'need' => max(0, $need)];
                }
                // Per centre: reserves, filled after the rooms. Hand-added reserves without a known
                // centre are given to centres that still need one.
                $centreNames = self::slotCentres($slotRooms);
                $centreBuckets = ['RESERVE' => []];
                foreach (['RESERVE'] as $role) {
                    $haveC = array_fill(0, count($centreNames), 0);
                    $looseC = [];
                    foreach ($manual[$k] ?? [] as $a) {
                        if ($a['role'] !== $role) {
                            continue;
                        }
                        $i = $a['centre'] !== null ? array_search($a['centre'], $centreNames, true) : false;
                        if ($i !== false) {
                            $haveC[$i]++;
                        } else {
                            $looseC[] = $a;
                        }
                    }
                    foreach ($centreNames as $i => $c) {
                        $need = self::centreReserves(count(array_filter($slotRooms, fn ($r) => $r['centre'] === $c)), $roster) - $haveC[$i];
                        while ($need > 0 && $looseC) {
                            $a = array_shift($looseC);
                            if ($c !== null) {
                                $postToCentre->execute(['c' => $c, 'id' => $a['id']]);
                            }
                            $need--;
                        }
                        $centreBuckets[$role][] = ['role' => $role, 'room' => null, 'centre' => $c, 'need' => max(0, $need)];
                    }
                }
                $buckets = array_merge($buckets, $centreBuckets['RESERVE']);

                // Free for this slot, leaving the designation limit aside.
                $freeHere = static function (int $id) use (&$dayCount, $date, $slotId, $roster, $unavailable, $staff, $slotDepts): bool {
                    return ($dayCount[$id][$date] ?? 0) < $roster['max_per_day']
                        && !self::isUnavailable($unavailable, $id, $date, $slotId)
                        && !($roster['exclude_own_department'] && $staff[$id]['dept'] !== null && isset($slotDepts[$staff[$id]['dept']]));
                };

                foreach ($buckets as $b) {
                    $picked = [];
                    while (true) {
                        foreach ($queue as $id) {
                            if (count($picked) >= $b['need']) {
                                break;
                            }
                            if (isset($taken[$id]) || !$freeHere($id)
                                || ($b['role'] === 'RESERVE' && (!$staff[$id]['reserve']
                                    || ($reserveLimit > 0 && ($reserveCount[$id] ?? 0) >= $reserveLimit)))
                                || ($staff[$id]['cap'] !== null && ($totalCount[$id] ?? 0) >= $staff[$id]['cap'])) {
                                continue;
                            }
                            $picked[] = $id;
                            $taken[$id] = true;
                            $dayCount[$id][$date] = ($dayCount[$id][$date] ?? 0) + 1;
                            $totalCount[$id] = ($totalCount[$id] ?? 0) + 1;
                        }
                        if (!$autoRaise || $b['role'] === 'RESERVE' || count($picked) >= $b['need']) {
                            break;
                        }
                        // Staff exhausted: raise one designation's limit by one duty - Assistant first,
                        // then Associate, then Professor - choosing the first one with someone free here.
                        $blocked = [];
                        foreach ($queue as $id) {
                            if (!isset($taken[$id]) && $freeHere($id) && $staff[$id]['cap'] !== null
                                && ($totalCount[$id] ?? 0) >= $staff[$id]['cap']) {
                                $blocked[$staff[$id]['canon']] = true;
                            }
                        }
                        $canon = null;
                        foreach (array_keys(self::RAISE_COLUMNS) as $c) {
                            if (isset($blocked[$c])) {
                                $canon = $c;
                                break;
                            }
                        }
                        if ($canon === null || $roster[self::CAP_COLUMNS[$canon]] + $raised[$canon] >= 255) {
                            break; // a higher limit would not help anyone take this
                        }
                        $raised[$canon]++;
                        foreach ($staff as $sid => $st) {
                            if ($st['canon'] === $canon && $st['cap'] !== null) {
                                $staff[$sid]['cap']++;
                            }
                        }
                    }
                    foreach ($picked as $id) {
                        if ($b['role'] === 'RESERVE') {
                            $reserveCount[$id] = ($reserveCount[$id] ?? 0) + 1;
                        }
                        $insert->execute(['r' => $roster['id'], 'd' => $date, 's' => $slotId, 'room' => $b['room']['id'] ?? null,
                            'centre' => $b['centre'] ?? null, 'staff' => $id, 'role' => $b['role'], 'u' => $userId]);
                    }
                    $queue = $moveToBack($queue, $picked);
                    $assigned += count($picked);
                    $missing = $b['need'] - count($picked);
                    if ($missing > 0) {
                        $shortfall += $missing;
                        $shortSlots[] = ['exam_date' => $date, 'time_slot_label' => $slot['time_slot_label'], 'role' => $b['role'],
                            'room' => $b['room']['room'] ?? null, 'centre' => $b['centre'] ?? null, 'missing' => $missing];
                    }
                }
            }

            $pdo->prepare('UPDATE duty_rosters SET generated_at = NOW(), generated_by = :u WHERE id = :id')
                ->execute(['u' => $userId, 'id' => $roster['id']]);
            if (self::hasRaiseColumns($pdo)) {
                $pdo->prepare('UPDATE duty_rosters SET raised_asst = :a, raised_assoc = :b, raised_prof = :c WHERE id = :id')
                    ->execute(['a' => $raised['Assistant Professor'], 'b' => $raised['Associate Professor'], 'c' => $raised['Professor'], 'id' => $roster['id']]);
            }

            // Limits raised by this generation, for the message.
            $raisedCaps = [];
            foreach ($raised as $canon => $n) {
                if ($n > 0) {
                    $base = $roster[self::CAP_COLUMNS[$canon]];
                    $raisedCaps[] = ['designation' => $canon, 'from' => $base, 'to' => $base + $n];
                }
            }

            return ['slots' => count($slots), 'assigned' => $assigned, 'kept_manual' => $keptManual, 'shortfall' => $shortfall,
                'short_slots' => $shortSlots, 'raised_caps' => $raisedCaps];
        });
    }

    /** True once migration 011 (auto-raise columns) has run. */
    private static function hasRaiseColumns(PDO $pdo): bool
    {
        return (int) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
            AND table_name = 'duty_rosters' AND column_name = 'raised_asst'")->fetchColumn() > 0;
    }

    // ---- Manual edits -------------------------------------------------------------------

    private static function staffOrFail(PDO $pdo, int $staffId): array
    {
        $stmt = $pdo->prepare('SELECT id, employee_code, name, designation, department_id, is_active FROM staff WHERE id = :id');
        $stmt->execute(['id' => $staffId]);
        $s = $stmt->fetch();
        if (!$s) {
            throw new HttpException(404, 'NOT_FOUND', 'Staff member not found');
        }
        return $s;
    }

    private static function assignmentOrFail(PDO $pdo, int $id): array
    {
        $stmt = $pdo->prepare('SELECT * FROM duty_assignments WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        $a = $stmt->fetch();
        if (!$a) {
            throw new HttpException(404, 'NOT_FOUND', 'Duty assignment not found');
        }
        $a['time_slot_id'] = (int) $a['time_slot_id'];
        $a['staff_id'] = (int) $a['staff_id'];
        $a['roster_id'] = (int) $a['roster_id'];
        return $a;
    }

    /**
     * Checks putting $staff on duty in a slot. Hard problems throw (409 DUTY_BLOCKED); soft ones
     * (on leave, over the daily limit, own-department paper) are returned as warnings.
     * $ignoreIds: assignments that are being replaced/moved and must not count against the staff member.
     *
     * @return string[]
     */
    private static function check(PDO $pdo, array $roster, array $staff, array $slot, array $ignoreIds = [], ?string $role = null): array
    {
        if (!(int) $staff['is_active']) {
            throw new HttpException(409, 'DUTY_BLOCKED', "{$staff['name']} is inactive");
        }
        $ignore = $ignoreIds ? ' AND id NOT IN (' . implode(',', array_map('intval', $ignoreIds)) . ')' : '';
        $stmt = $pdo->prepare('SELECT time_slot_id FROM duty_assignments WHERE roster_id = :r AND staff_id = :s AND exam_date = :d' . $ignore);
        $stmt->execute(['r' => $roster['id'], 's' => $staff['id'], 'd' => $slot['exam_date']]);
        $sameDay = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if (in_array($slot['time_slot_id'], $sameDay, true)) {
            throw new HttpException(409, 'DUTY_BLOCKED', "{$staff['name']} is already on duty in this slot");
        }
        $why = self::excludedStaff($pdo, $roster)[(int) $staff['id']] ?? null;
        if ($why !== null) {
            throw new HttpException(409, 'DUTY_BLOCKED', "{$staff['name']} is the {$why} of this examination and gets no other duties");
        }

        $warnings = [];
        if ($role === 'RESERVE' && !self::canBeReserve($staff['designation'] ?? null, $roster)) {
            $warnings[] = "{$staff['name']} is " . ($staff['designation'] ?: 'not an Assistant / Associate Professor') . '; reserves are kept to Assistant and Associate Professors';
        }
        if ($role === 'RESERVE' && $roster['max_reserve_per_person'] > 0) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM duty_assignments WHERE roster_id = :r AND staff_id = :s AND role = 'RESERVE'" . $ignore);
            $stmt->execute(['r' => $roster['id'], 's' => $staff['id']]);
            $haveReserve = (int) $stmt->fetchColumn();
            if ($haveReserve >= $roster['max_reserve_per_person']) {
                $warnings[] = "{$staff['name']} already has {$haveReserve} reserve duty(ies) this exam (limit {$roster['max_reserve_per_person']} per person)";
            }
        }
        if (count($sameDay) >= $roster['max_per_day']) {
            $warnings[] = "{$staff['name']} already has " . count($sameDay) . " duty(ies) on " . ddmmyyyy($slot['exam_date']) . " (daily limit {$roster['max_per_day']})";
        }
        $cap = self::maxDuties($staff['designation'] ?? null, $roster);
        if ($cap !== null) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM duty_assignments WHERE roster_id = :r AND staff_id = :s' . $ignore);
            $stmt->execute(['r' => $roster['id'], 's' => $staff['id']]);
            $have = (int) $stmt->fetchColumn();
            if ($have >= $cap) {
                $warnings[] = "{$staff['name']} already has {$have} duties this cycle (limit {$cap} for " . self::capDesignation($staff['designation']) . ')';
            }
        }
        $map = self::unavailabilityMap($pdo, $slot['exam_date'], $slot['exam_date']);
        if (self::isUnavailable($map, (int) $staff['id'], $slot['exam_date'], $slot['time_slot_id'])) {
            $warnings[] = "{$staff['name']} is marked unavailable on " . ddmmyyyy($slot['exam_date']);
        }
        if ($roster['exclude_own_department'] && $staff['department_id'] !== null && in_array((int) $staff['department_id'], $slot['department_ids'], true)) {
            $warnings[] = "{$staff['name']}'s own department has a paper in this slot";
        }
        return $warnings;
    }

    private static function confirmWarnings(array $warnings, bool $force): void
    {
        if ($warnings && !$force) {
            throw new HttpException(409, 'DUTY_CONFLICT', implode('. ', $warnings), ['warnings' => $warnings]);
        }
    }

    /**
     * $roomId: post the invigilator to this room of the slot's seating (null for reserves / no seating).
     * $centre: the centre a reserve serves; required when the slot has seating.
     */
    public static function addAssignment(int $cycleId, string $date, int $slotId, int $staffId, string $role, ?int $roomId, bool $force, int $userId, ?string $centre = null, bool $reappear = false): int
    {
        return Db::transaction(function (PDO $pdo) use ($cycleId, $date, $slotId, $staffId, $role, $roomId, $force, $userId, $centre, $reappear) {
            $roster = self::roster($cycleId, $pdo, true);
            self::assertEditable($roster);
            $slot = self::slotOrFail($cycleId, $date, $slotId, $pdo, $reappear);
            if ($reappear) {
                // Re-appear sessions: invigilators only, no rooms or centres.
                if (!self::hasReappearColumn($pdo)) {
                    throw new HttpException(409, 'MIGRATION_PENDING', 'Restart the app so the database update for re-appear duties runs');
                }
                $role = 'INVIGILATOR';
                $roomId = null;
                $centre = null;
            } elseif ($role === 'INVIGILATOR') {
                $centre = null;
            } else {
                $roomId = null;
                $names = self::slotCentres(self::rooms($pdo, $roster['id'])[self::key($date, $slotId)] ?? []);
                if ($names === [null]) {
                    $centre = null;
                } elseif ($centre === null || !in_array($centre, $names, true)) {
                    throw new HttpException(422, 'VALIDATION', 'Pick one of this session\'s centres: ' . implode(', ', $names));
                }
            }
            if ($roomId !== null) {
                $stmt = $pdo->prepare('SELECT id FROM duty_rooms WHERE id = :id AND roster_id = :r AND exam_date = :d AND time_slot_id = :s');
                $stmt->execute(['id' => $roomId, 'r' => $roster['id'], 'd' => $date, 's' => $slotId]);
                if (!$stmt->fetch()) {
                    throw new HttpException(422, 'VALIDATION', 'That room is not part of this session\'s seating');
                }
            }
            $staff = self::staffOrFail($pdo, $staffId);
            self::confirmWarnings(self::check($pdo, $roster, $staff, $slot, [], $role), $force);
            $params = ['r' => $roster['id'], 'd' => $date, 's' => $slotId, 'room' => $roomId, 'centre' => $centre, 'staff' => $staffId, 'role' => $role, 'u' => $userId];
            if ($reappear) {
                $pdo->prepare(
                    'INSERT INTO duty_assignments (roster_id, exam_date, time_slot_id, room_id, centre, staff_id, role, is_manual, is_reappear, created_by)
                     VALUES (:r, :d, :s, :room, :centre, :staff, :role, 1, 1, :u)'
                )->execute($params);
            } else {
                $pdo->prepare(
                    'INSERT INTO duty_assignments (roster_id, exam_date, time_slot_id, room_id, centre, staff_id, role, is_manual, created_by)
                     VALUES (:r, :d, :s, :room, :centre, :staff, :role, 1, :u)'
                )->execute($params);
            }
            return (int) $pdo->lastInsertId();
        });
    }

    /** Put another staff member on an existing duty (same slot, same room). */
    public static function replaceAssignment(int $id, int $staffId, bool $force): array
    {
        return Db::transaction(function (PDO $pdo) use ($id, $staffId, $force) {
            $a = self::assignmentOrFail($pdo, $id);
            $roster = self::rosterById($pdo, $a['roster_id'], true);
            self::assertEditable($roster);
            $slot = self::slotOrFail($roster['exam_cycle_id'], $a['exam_date'], $a['time_slot_id'], $pdo, !empty($a['is_reappear']));
            $staff = self::staffOrFail($pdo, $staffId);
            if ((int) $staff['id'] === $a['staff_id']) {
                throw new HttpException(422, 'VALIDATION', 'Pick a different staff member');
            }
            self::confirmWarnings(self::check($pdo, $roster, $staff, $slot, [$id], $a['role']), $force);
            $pdo->prepare('UPDATE duty_assignments SET staff_id = :s, is_manual = 1 WHERE id = :id')->execute(['s' => $staffId, 'id' => $id]);
            return ['old_staff_id' => $a['staff_id'], 'new_staff_id' => $staffId, 'exam_date' => $a['exam_date'], 'time_slot_id' => $a['time_slot_id']];
        });
    }

    /** Exchange the staff of two duties in different slots (each duty keeps its room). */
    public static function swapAssignments(int $aId, int $bId, bool $force): array
    {
        return Db::transaction(function (PDO $pdo) use ($aId, $bId, $force) {
            $a = self::assignmentOrFail($pdo, $aId);
            $b = self::assignmentOrFail($pdo, $bId);
            if ($a['roster_id'] !== $b['roster_id']) {
                throw new HttpException(422, 'VALIDATION', 'Both duties must belong to the same roster');
            }
            if ($a['exam_date'] === $b['exam_date'] && $a['time_slot_id'] === $b['time_slot_id']) {
                throw new HttpException(422, 'VALIDATION', 'Both duties are in the same slot; nothing to swap');
            }
            $roster = self::rosterById($pdo, $a['roster_id'], true);
            self::assertEditable($roster);
            $slotA = self::slotOrFail($roster['exam_cycle_id'], $a['exam_date'], $a['time_slot_id'], $pdo, !empty($a['is_reappear']));
            $slotB = self::slotOrFail($roster['exam_cycle_id'], $b['exam_date'], $b['time_slot_id'], $pdo, !empty($b['is_reappear']));
            $staffA = self::staffOrFail($pdo, $a['staff_id']);
            $staffB = self::staffOrFail($pdo, $b['staff_id']);
            $warnings = array_merge(
                self::check($pdo, $roster, $staffB, $slotA, [$aId, $bId], $a['role']),
                self::check($pdo, $roster, $staffA, $slotB, [$aId, $bId], $b['role']),
            );
            self::confirmWarnings($warnings, $force);
            $upd = $pdo->prepare('UPDATE duty_assignments SET staff_id = :s, is_manual = 1 WHERE id = :id');
            $upd->execute(['s' => $b['staff_id'], 'id' => $aId]);
            $upd->execute(['s' => $a['staff_id'], 'id' => $bId]);
            return ['a' => $aId, 'b' => $bId];
        });
    }

    public static function removeAssignment(int $id): array
    {
        return Db::transaction(function (PDO $pdo) use ($id) {
            $a = self::assignmentOrFail($pdo, $id);
            self::assertEditable(self::rosterById($pdo, $a['roster_id'], true));
            $pdo->prepare('DELETE FROM duty_assignments WHERE id = :id')->execute(['id' => $id]);
            return $a;
        });
    }

    /** Every active staff member with their eligibility for one slot, eligible + least loaded first. */
    public static function candidates(int $cycleId, string $date, int $slotId, bool $reappear = false): array
    {
        $pdo = Db::conn();
        $roster = self::roster($cycleId, $pdo);
        $slot = self::slotOrFail($cycleId, $date, $slotId, $pdo, $reappear);
        $unavailable = self::unavailabilityMap($pdo, $date, $date);

        $stmt = $pdo->prepare('SELECT staff_id, exam_date, time_slot_id, role FROM duty_assignments WHERE roster_id = :r');
        $stmt->execute(['r' => $roster['id']]);
        $total = [];
        $reserves = [];
        $sameDay = [];
        $inSlot = [];
        foreach ($stmt->fetchAll() as $a) {
            $sid = (int) $a['staff_id'];
            $total[$sid] = ($total[$sid] ?? 0) + 1;
            if ($a['role'] === 'RESERVE') {
                $reserves[$sid] = ($reserves[$sid] ?? 0) + 1;
            }
            if ($a['exam_date'] === $date) {
                $sameDay[$sid] = ($sameDay[$sid] ?? 0) + 1;
                if ((int) $a['time_slot_id'] === $slotId) {
                    $inSlot[$sid] = true;
                }
            }
        }

        $rows = $pdo->query(
            'SELECT s.id, s.employee_code, s.name, s.designation, s.department_id, d.name AS department_name
             FROM staff s LEFT JOIN departments d ON d.id = s.department_id WHERE s.is_active = 1'
        )->fetchAll();
        $excluded = self::excludedStaff($pdo, $roster);
        $out = [];
        foreach ($rows as $s) {
            $sid = (int) $s['id'];
            $flags = [];
            if (isset($excluded[$sid])) {
                $flags[] = $excluded[$sid];
            }
            if (isset($inSlot[$sid])) {
                $flags[] = 'On duty in this slot';
            }
            if (($sameDay[$sid] ?? 0) >= $roster['max_per_day']) {
                $flags[] = 'Daily limit reached';
            }
            $cap = self::maxDuties($s['designation'], $roster);
            if ($cap !== null && ($total[$sid] ?? 0) >= $cap) {
                $flags[] = "Cycle limit reached ({$cap})";
            }
            if (self::isUnavailable($unavailable, $sid, $date, $slotId)) {
                $flags[] = 'Unavailable';
            }
            if ($roster['exclude_own_department'] && $s['department_id'] !== null && in_array((int) $s['department_id'], $slot['department_ids'], true)) {
                $flags[] = 'Own department paper';
            }
            $out[] = [
                'staff_id' => $sid, 'employee_code' => $s['employee_code'], 'name' => $s['name'],
                'designation' => $s['designation'], 'department_name' => $s['department_name'],
                'duties' => $total[$sid] ?? 0, 'flags' => $flags,
                'can_reserve' => self::canBeReserve($s['designation'], $roster),
                'reserve_duties' => $reserves[$sid] ?? 0,
                'reserve_limit_reached' => $roster['max_reserve_per_person'] > 0 && ($reserves[$sid] ?? 0) >= $roster['max_reserve_per_person'],
                'blocked' => isset($inSlot[$sid]) || isset($excluded[$sid]), 'eligible' => !$flags,
            ];
        }
        usort($out, fn ($a, $b) => [$a['blocked'], !$a['eligible'], $a['duties'], $a['name']] <=> [$b['blocked'], !$b['eligible'], $b['duties'], $b['name']]);
        return $out;
    }

    // ---- Deputy Superintendents (one per centre, whole cycle) -------------------------------

    /**
     * Make $staffId the Deputy Superintendent of $centre for the whole cycle, or remove the centre's
     * deputy ($staffId null). A person can be deputy of one centre only, and not the Superintendent.
     * Their per-session duties are removed (removed_duties); regenerate to refill those slots.
     *
     * @return array{centre:string, staff_id:?int, removed_duties:int}
     */
    public static function setCentreDeputy(int $cycleId, string $centre, ?int $staffId, int $userId): array
    {
        return Db::transaction(function (PDO $pdo) use ($cycleId, $centre, $staffId, $userId) {
            $roster = self::roster($cycleId, $pdo, true);
            self::assertEditable($roster);
            $known = array_unique(array_merge(self::cycleCentres(self::rooms($pdo, $roster['id'])), array_keys(self::deputyMap($pdo, $roster['id'])),
                self::reappearCentre($roster) !== null ? [self::reappearCentre($roster)] : []));
            if (!in_array($centre, $known, true)) {
                throw new HttpException(422, 'VALIDATION', "Unknown centre \"{$centre}\". Centres come from the seating allotment.");
            }
            if ($staffId === null) {
                $pdo->prepare('DELETE FROM duty_centre_deputies WHERE roster_id = :r AND centre = :c')->execute(['r' => $roster['id'], 'c' => $centre]);
                return ['centre' => $centre, 'staff_id' => null, 'removed_duties' => 0];
            }
            $staff = self::staffOrFail($pdo, $staffId);
            if (!(int) $staff['is_active']) {
                throw new HttpException(409, 'DUTY_BLOCKED', "{$staff['name']} is inactive");
            }
            if ($roster['superintendent_staff_id'] === $staffId) {
                throw new HttpException(409, 'DUTY_BLOCKED', "{$staff['name']} is the Superintendent of this examination");
            }
            $other = $pdo->prepare('SELECT centre FROM duty_centre_deputies WHERE roster_id = :r AND staff_id = :s AND centre <> :c');
            $other->execute(['r' => $roster['id'], 's' => $staffId, 'c' => $centre]);
            if (($was = $other->fetchColumn()) !== false) {
                throw new HttpException(409, 'DUTY_BLOCKED', "{$staff['name']} is already the Deputy Superintendent of centre {$was}");
            }
            $pdo->prepare(
                'INSERT INTO duty_centre_deputies (roster_id, centre, staff_id, created_by) VALUES (:r, :c, :s, :u)
                 ON DUPLICATE KEY UPDATE staff_id = VALUES(staff_id), created_by = VALUES(created_by)'
            )->execute(['r' => $roster['id'], 'c' => $centre, 's' => $staffId, 'u' => $userId]);
            return ['centre' => $centre, 'staff_id' => $staffId, 'removed_duties' => self::dropDuties($pdo, $roster['id'], $staffId)];
        });
    }

    /** Make $staffId the Superintendent of the whole examination, or clear it (null). */
    public static function setSuperintendent(int $cycleId, ?int $staffId): array
    {
        return Db::transaction(function (PDO $pdo) use ($cycleId, $staffId) {
            $roster = self::roster($cycleId, $pdo, true);
            self::assertEditable($roster);
            $removed = 0;
            if ($staffId !== null) {
                $staff = self::staffOrFail($pdo, $staffId);
                if (!(int) $staff['is_active']) {
                    throw new HttpException(409, 'DUTY_BLOCKED', "{$staff['name']} is inactive");
                }
                $dep = $pdo->prepare('SELECT centre FROM duty_centre_deputies WHERE roster_id = :r AND staff_id = :s');
                $dep->execute(['r' => $roster['id'], 's' => $staffId]);
                if (($centre = $dep->fetchColumn()) !== false) {
                    throw new HttpException(409, 'DUTY_BLOCKED', "{$staff['name']} is the Deputy Superintendent of centre {$centre}; remove that first");
                }
                $removed = self::dropDuties($pdo, $roster['id'], $staffId);
            }
            $pdo->prepare('UPDATE duty_rosters SET superintendent_staff_id = :s WHERE id = :id')->execute(['s' => $staffId, 'id' => $roster['id']]);
            return ['staff_id' => $staffId, 'removed_duties' => $removed];
        });
    }

    /** Removes every per-session duty of a staff member in the roster (they now have a whole-exam role). */
    private static function dropDuties(PDO $pdo, int $rosterId, int $staffId): int
    {
        $del = $pdo->prepare('DELETE FROM duty_assignments WHERE roster_id = :r AND staff_id = :s');
        $del->execute(['r' => $rosterId, 's' => $staffId]);
        return $del->rowCount();
    }

    // ---- Unavailability -----------------------------------------------------------------

    public static function listUnavailability(int $cycleId): array
    {
        $pdo = Db::conn();
        $cycle = self::cycle($cycleId, $pdo);
        $stmt = $pdo->prepare(
            'SELECT u.id, u.staff_id, u.date_from, u.date_to, u.time_slot_id, u.reason,
                    s.employee_code, s.name, d.name AS department_name, t.label AS time_slot_label
             FROM staff_unavailability u
             JOIN staff s ON s.id = u.staff_id
             LEFT JOIN departments d ON d.id = s.department_id
             LEFT JOIN time_slots t ON t.id = u.time_slot_id
             WHERE u.date_to >= :f AND u.date_from <= :t
             ORDER BY u.date_from, s.name'
        );
        $stmt->execute(['f' => $cycle['start_date'], 't' => $cycle['end_date']]);
        return $stmt->fetchAll();
    }

    /** @return array{id:int, conflicting_duties:int} */
    public static function addUnavailability(array $data, int $userId): array
    {
        $pdo = Db::conn();
        self::staffOrFail($pdo, $data['staff_id']);
        if ($data['date_to'] < $data['date_from']) {
            throw new HttpException(422, 'VALIDATION', 'Validation failed', ['date_to' => 'Must be on or after the start date']);
        }
        $pdo->prepare(
            'INSERT INTO staff_unavailability (staff_id, date_from, date_to, time_slot_id, reason, created_by)
             VALUES (:staff_id, :date_from, :date_to, :time_slot_id, :reason, :u)'
        )->execute([
            'staff_id' => $data['staff_id'], 'date_from' => $data['date_from'], 'date_to' => $data['date_to'],
            'time_slot_id' => $data['time_slot_id'] ?? null, 'reason' => $data['reason'] ?? null, 'u' => $userId,
        ]);
        $id = (int) $pdo->lastInsertId();

        // Existing duties that now clash, so the Exam Cell knows to regenerate or replace them.
        $sql = 'SELECT COUNT(*) AS c FROM duty_assignments WHERE staff_id = :s AND exam_date BETWEEN :f AND :t';
        $params = ['s' => $data['staff_id'], 'f' => $data['date_from'], 't' => $data['date_to']];
        if (!empty($data['time_slot_id'])) {
            $sql .= ' AND time_slot_id = :slot';
            $params['slot'] = $data['time_slot_id'];
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return ['id' => $id, 'conflicting_duties' => (int) $stmt->fetch()['c']];
    }

    public static function deleteUnavailability(int $id): void
    {
        $stmt = Db::conn()->prepare('DELETE FROM staff_unavailability WHERE id = :id');
        $stmt->execute(['id' => $id]);
        if ($stmt->rowCount() === 0) {
            throw new HttpException(404, 'NOT_FOUND', 'Unavailability entry not found');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Roll-wise seating plan: one page per room per session, the room drawn as on the Exam Branch's
 * plans (ROW blocks side by side, one column per seat, one line per desk) with the roll number on
 * every seat.
 *
 * Built from the saved seating of each session (who sits in which room, however it was made) and
 * the room's desk rows from Admin > Rooms & Capacity: the room is filled with the same
 * rules as the automatic allotment (SeatAllotter::drawRoom), then roll numbers are given out down
 * each seat column, row after row. Each programme's roll list is used in order across the rooms of
 * the session, so the first room of a programme gets its first rolls. Without a roll list the seat
 * shows the programme's serial number.
 */
class SeatPlanService
{
    /** Light fills for the groups of a room (they print as pale greys too); the tag letter tells them apart. */
    public const COLOURS = ['#dbeafe', '#fde68a', '#d1fae5', '#fbcfe8', '#e9d5ff', '#fed7aa', '#ccfbf1', '#e5e7eb', '#fecaca', '#d9f99d'];
    private const PLAIN_ROW_DESKS = 10;

    /**
     * @param array $overview DutyService::overview()
     * @param array $pools    RollService::pools()
     * @param list<array> $rooms RoomService::all()
     * @param array{date?:?string, slot_id?:?int, centre?:?string, room?:?string} $filter
     * @return list<array> pages, in date / session / room order
     */
    public static function pages(array $overview, array $pools, array $rooms, array $filter = []): array
    {
        $master = [];
        foreach ($rooms as $r) {
            $master[mb_strtolower($r['label'])] = $r;
        }
        $pages = [];
        foreach ($overview['slots'] as $s) {
            if (empty($s['has_seating'])) {
                continue;
            }
            if (!empty($filter['date']) && $s['exam_date'] !== $filter['date']) {
                continue;
            }
            if (!empty($filter['slot_id']) && (int) $s['time_slot_id'] !== (int) $filter['slot_id']) {
                continue;
            }
            $next = [];   // roll list => next index, across the rooms of this session
            // Students on a paper's own list (electives) write that paper in this session, so the
            // programme's full list skips them for its other papers.
            $next['#skip'] = [];
            foreach ($s['rooms'] as $room) {
                foreach (self::roomGroups($room) as $g) {
                    $own = count($g['codes']) === 1 ? RollService::poolKey($g['program'], $g['semester'], $g['codes'][0]) : null;
                    if ($own !== null && isset($pools[$own])) {
                        foreach ($pools[$own] as $x) {
                            $next['#skip'][RollService::poolKey($g['program'], $g['semester'])][$x['roll']] = true;
                        }
                    }
                }
            }
            foreach ($s['rooms'] as $room) {
                // Every room of the session is planned (so the rolls run on in order); only the chosen ones are printed.
                $page = self::roomPage($s, $room, $master[mb_strtolower((string) $room['room'])] ?? null, $pools, $next);
                if (isset($filter['centre']) && $filter['centre'] !== null && $filter['centre'] !== '' && mb_strtolower((string) $room['centre']) !== mb_strtolower($filter['centre'])) {
                    continue;
                }
                if (!empty($filter['room']) && mb_strtolower((string) $room['room']) !== mb_strtolower($filter['room'])) {
                    continue;
                }
                $pages[] = $page;
            }
        }
        return $pages;
    }

    /** The groups (programme + semester) seated in a room, with their paper(s), from the saved seating. */
    public static function roomGroups(array $room): array
    {
        $courses = $room['courses'] ?? [];
        $groups = [];
        $programs = array_values(array_filter($room['programs'] ?? [], fn ($p) => trim((string) $p['program']) !== ''));
        if ($programs) {
            $known = array_sum(array_map(fn ($p) => (int) ($p['students'] ?? 0), $programs));
            $unknown = array_values(array_filter(array_keys($programs), fn ($i) => $programs[$i]['students'] === null));
            $rest = max(0, (int) $room['students'] - $known);
            foreach ($programs as $i => $p) {
                $n = $p['students'];
                if ($n === null) {
                    // Students not given for this programme: share out what the room count leaves.
                    $pos = array_search($i, $unknown, true);
                    $n = intdiv($rest, count($unknown)) + ($pos < $rest % count($unknown) ? 1 : 0);
                }
                $key = DutyService::programKey($p['program'], $p['semester']);
                $codes = [];
                $names = [];
                foreach ($courses as $c) {
                    foreach ($c['groups'] ?? [] as $g) {
                        if (DutyService::programKey((string) $g['program'], $g['semester']) === $key) {
                            $codes[] = $c['code'];
                            $names[] = (string) ($c['name'] ?? '');
                            break;
                        }
                    }
                }
                if ((int) $n > 0) {
                    $groups[] = ['program' => trim((string) $p['program']), 'semester' => (int) $p['semester'], 'codes' => $codes, 'names' => $names, 'students' => (int) $n];
                }
            }
        } elseif ((int) $room['students'] > 0) {
            // Seating without programmes: one group for the room's papers.
            $codes = array_column($courses, 'code') ?: ($room['course_codes'] ?? []);
            $groups[] = ['program' => '', 'semester' => 0, 'codes' => array_values($codes), 'names' => array_column($courses, 'name'), 'students' => (int) $room['students']];
        }
        return $groups;
    }

    private static function roomPage(array $s, array $room, ?array $master, array $pools, array &$next): array
    {
        $groups = self::roomGroups($room);
        $students = (int) $room['students'];
        $plain = $master === null;
        if ($plain) {
            // Room not in Admin > Rooms & Capacity: one seat per desk, in rows of 10.
            $rows = [];
            for ($left = max(1, $students); $left > 0; $left -= self::PLAIN_ROW_DESKS) {
                $rows[] = [min(self::PLAIN_ROW_DESKS, $left), 1];
            }
            $master = ['rows' => $rows, 'desks' => array_sum(array_column($rows, 0)), 'capacity' => array_sum(array_column($rows, 0)), 'picked' => null];
        }
        $plannerRoom = $master + ['label' => $room['room'], 'centre' => $room['centre'], 'floor' => $room['floor'] ?? ''];
        // A room seated beyond its set capacity (by hand) still shows everyone it can.
        $seats = !empty($plannerRoom['rows']) ? RoomService::layoutSeats($plannerRoom['rows']) : (int) $plannerRoom['capacity'];
        if (empty($plannerRoom['picked']) && $students > (int) $plannerRoom['capacity']) {
            $plannerRoom['capacity'] = min($seats, $students);
        }
        $entries = [];
        foreach ($groups as $i => $g) {
            // One paper = one code (two programmes writing the same code never share a desk).
            $paper = count($g['codes']) === 1 ? $g['codes'][0] : 'G' . $i . ':' . DutyService::programKey($g['program'], $g['semester']);
            $entries[] = ['program' => $g['program'] !== '' ? $g['program'] : '#' . $i, 'semester' => $g['semester'], 'course_code' => $paper, 'student_count' => $g['students']];
        }
        $drawn = SeatAllotter::drawRoom($entries, $plannerRoom);
        // Roll list of each group: the paper's own list (electives), else the programme's.
        $poolOf = [];
        foreach ($groups as $i => $g) {
            $own = count($g['codes']) === 1 ? RollService::poolKey($g['program'], $g['semester'], $g['codes'][0]) : null;
            $poolOf[$i] = $own !== null && isset($pools[$own]) ? $own : RollService::poolKey($g['program'], $g['semester']);
        }
        $serial = [];   // group => seats given in this room
        $legend = [];
        foreach ($groups as $i => $g) {
            $legend[$i] = $g + ['tag' => self::tag($i), 'colour' => self::COLOURS[$i % count(self::COLOURS)], 'seated' => 0, 'rolls' => [], 'has_list' => isset($pools[$poolOf[$i]])];
        }
        $take = function (int $gi) use (&$next, &$serial, &$legend, $poolOf, $pools): string {
            $pool = $poolOf[$gi];
            $idx = $next[$pool] ?? 0;
            $skip = $next['#skip'][$pool] ?? [];
            while ($skip && isset($pools[$pool][$idx]) && isset($skip[$pools[$pool][$idx]['roll']])) {
                $idx++;
            }
            $next[$pool] = $idx + 1;
            $serial[$gi] = ($serial[$gi] ?? 0) + 1;
            $legend[$gi]['seated']++;
            $roll = $pools[$pool][$idx]['roll'] ?? null;
            $label = $roll ?? (self::shortName($legend[$gi]) . '-' . str_pad((string) ($idx + 1), 2, '0', STR_PAD_LEFT));
            $legend[$gi]['rolls'][] = $label;
            if ($roll === null) {
                $legend[$gi]['missing'] = ($legend[$gi]['missing'] ?? 0) + 1;
            }
            return $label;
        };
        // Rolls down each seat column, row after row.
        $rowsOut = [];
        foreach ($drawn['rows'] as $row) {
            $cells = array_fill(0, $row['seats'], array_fill(0, $row['desks'], null));
            for ($c = 0; $c < $row['seats']; $c++) {
                for ($d = 0; $d < $row['desks']; $d++) {
                    $gi = $row['cols'][$c][$d];
                    if ($gi === null) {
                        continue;
                    }
                    $cells[$c][$d] = ['roll' => $take($gi), 'g' => $gi];
                }
            }
            $rowsOut[] = ['desks' => $row['desks'], 'seats' => $row['seats'], 'cells' => $cells];
        }
        // Students the room could not show (seated beyond its seats, or one paper more than its desks).
        $overflow = [];
        foreach ($drawn['left'] as $gi => $n) {
            if ($n > 0) {
                $list = [];
                for ($k = 0; $k < $n; $k++) {
                    $list[] = $take($gi);
                }
                $overflow[] = ['g' => $gi, 'rolls' => $list];
            }
        }
        foreach ($legend as &$l) {
            $l['range'] = self::ranges($l['rolls']);
        }
        unset($l);
        return [
            's' => $s, 'room' => (string) $room['room'], 'centre' => (string) $room['centre'], 'floor' => (string) ($room['floor'] ?? ''),
            'students' => $students, 'rows' => $rowsOut, 'groups' => array_values($legend), 'overflow' => $overflow, 'plain' => $plain,
            'invigilators' => array_map(fn ($a) => ['name' => $a['name'], 'employee_code' => $a['employee_code'] ?? ''], $room['invigilators'] ?? []),
            'seats' => array_sum(array_map(fn ($r) => $r['desks'] * $r['seats'], $rowsOut)),
            'columns' => array_sum(array_column($rowsOut, 'seats')),
        ];
    }

    public static function tag(int $i): string
    {
        return $i < 26 ? chr(65 + $i) : chr(65 + intdiv($i, 26) - 1) . chr(65 + $i % 26);
    }

    /** Short programme name for serial labels: "M.Sc. Botany" -> "MSCBOT". */
    private static function shortName(array $g): string
    {
        if ($g['program'] === '') {
            return $g['codes'][0] ?? 'S';
        }
        $words = preg_split('/[\s.\-()]+/u', $g['program'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = '';
        foreach ($words as $w) {
            $out .= mb_strtoupper(mb_substr($w, 0, mb_strlen($w) > 3 ? 3 : mb_strlen($w)));
        }
        return mb_substr($out, 0, 10) . ($g['semester'] ? $g['semester'] : '');
    }

    /** ["25B01","25B02","25B03","25B07"] -> "25B01 – 25B03, 25B07" (runs of consecutive rolls joined). */
    public static function ranges(array $rolls): string
    {
        $parts = [];
        $n = count($rolls);
        for ($i = 0; $i < $n;) {
            $j = $i;
            while ($j + 1 < $n && self::follows($rolls[$j], $rolls[$j + 1])) {
                $j++;
            }
            $parts[] = $j > $i ? $rolls[$i] . ' – ' . $rolls[$j] : $rolls[$i];
            $i = $j + 1;
        }
        return implode(', ', $parts);
    }

    private static function follows(string $a, string $b): bool
    {
        if (!preg_match('/^(.*?)(\d+)$/', $a, $ma) || !preg_match('/^(.*?)(\d+)$/', $b, $mb)) {
            return false;
        }
        return $ma[1] === $mb[1] && (int) $mb[2] === (int) $ma[2] + 1;
    }
}

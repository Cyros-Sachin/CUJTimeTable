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
 * shows the programme's serial number. A class in the same room in several sessions is drawn on the same
 * seats each time.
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
        $drawings = self::drawings($overview, $master)[0];
        $days = array_values(array_unique(array_column($overview['slots'], 'exam_date')));
        sort($days);
        $pages = [];
        foreach ($overview['slots'] as $si => $s) {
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
            // Rolls with a saved seat (re-appear students) are not given out again.
            foreach ($drawings[$si] as $drawing) {
                foreach ($drawing['groups'] as $g => $grp) {
                    if ($re = DutyService::reappearParts($grp['program'])) {
                        $pool = RollService::poolKey($re[0], $grp['semester'], RollService::REAPPEAR . $re[1]);
                        foreach (self::savedRolls($drawing['drawn'], $g, $pools[$pool] ?? []) as $roll) {
                            $next['#skip'][$pool][$roll] = true;
                        }
                    }
                }
            }
            foreach ($s['rooms'] as $i => $room) {
                // Every room of the session is planned (so the rolls run on in order); only the chosen ones are printed.
                $page = self::roomPage($s, $room, $drawings[$si][$i], $pools, $next)
                    + ['room_name' => $master[mb_strtolower((string) $room['room'])]['name'] ?? (string) $room['room'], 'day' => array_search($s['exam_date'], $days, true) + 1];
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

    /** Saved rolls of group $g that are still on its roll list: "row.seat.desk" => roll. */
    private static function savedRolls(array $drawn, int $g, array $pool): array
    {
        $listed = array_fill_keys(array_column($pool, 'roll'), true);
        return array_filter($drawn['rolls'] ?? [], function ($roll, $cell) use ($drawn, $g, $listed) {
            [$r, $s, $d] = explode('.', (string) $cell);
            return $drawn['rows'][(int) $r]['cols'][(int) $s][(int) $d] === $g && isset($listed[$roll]);
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Re-appear students seated along with regular ones get sheets of their own, one for all days while no seat
     * is shared and nobody changes seat.
     * One notice per room and seating: the sessions in which a room has the same students on the same seats are put together.
     *
     * @param list<array> $pages pages()
     * @return list<array> centre by centre, the first page of each, with 'sessions' => list of {s, day} and 'sheets' => notices of that room
     */
    public static function notices(array $pages): array
    {
        // Re-appear students change from day to day: a sheet of their own, so that the classes keep one sheet for all days.
        $split = [];
        foreach ($pages as $p) {
            $is = array_map(fn ($g) => DutyService::reappearParts($g['program']) !== null, $p['groups']);
            foreach (array_unique($is) as $re) {
                $q = $p;
                $q['reappear'] = $re;
                $q['groups'] = array_values(array_filter($p['groups'], fn ($i) => $is[$i] === $re, ARRAY_FILTER_USE_KEY));
                $q['overflow'] = array_values(array_filter($p['overflow'], fn ($o) => $is[$o['g']] === $re));
                foreach ($q['rows'] as &$row) {
                    $row['cells'] = array_map(fn ($col) => array_map(fn ($cell) => $cell !== null && $is[$cell['g']] === $re ? $cell : null, $col), $row['cells']);
                }
                unset($row);
                $split[] = $q;
            }
        }
        $split = self::joinReappear($split);
        $out = [];
        foreach ($split as $p) {
            $key = $p['room'] . '|' . (int) $p['reappear'] . '|' . md5((string) json_encode([
                array_map(fn ($r) => array_map(fn ($col) => array_map(fn ($cell) => $cell['roll'] ?? null, $col), $r['cells']), $p['rows']),
                array_column($p['overflow'], 'rolls'),
                array_map(fn ($g) => [$g['program'], $g['semester']], $p['groups']),
            ]));
            $out[$key] ??= $p + ['sessions' => []];
            array_push($out[$key]['sessions'], ...($p['days'] ?? [['s' => $p['s'], 'day' => $p['day']]]));
        }
        $sheets = array_count_values(array_map(fn ($p) => $p['room'] . '|' . (int) $p['reappear'], $out));
        foreach ($out as &$p) {
            $p['sheets'] = $sheets[$p['room'] . '|' . (int) $p['reappear']];
        }
        unset($p);
        // Sheets of one room together, rooms in their usual order.
        $first = array_flip(array_values(array_unique(array_column($out, 'room'))));
        usort($out, fn ($a, $b) => strnatcasecmp($a['centre'], $b['centre']) ?: [$first[$a['room']], $a['reappear']] <=> [$first[$b['room']], $b['reappear']]);
        return $out;
    }

    /** Put the re-appear pages of a room together while every seat has one student and every student one seat. */
    private static function joinReappear(array $pages): array
    {
        $seat = [];     // roll => room and seat, false when it differs from day to day
        $each = function (array $p, callable $do): void {
            foreach ($p['rows'] as $ri => $row) {
                foreach ($row['cells'] as $c => $col) {
                    foreach ($col as $d => $cell) {
                        if ($cell !== null) {
                            $do($ri, $c, $d, $cell);
                        }
                    }
                }
            }
        };
        foreach ($pages as $p) {
            if ($p['reappear']) {
                $each($p, function ($ri, $c, $d, $cell) use (&$seat, $p): void {
                    $at = "{$p['room']}|{$ri}.{$c}.{$d}";
                    $seat[$cell['roll']] = ($seat[$cell['roll']] ?? $at) === $at ? $at : false;
                });
            }
        }
        $out = [];
        $open = [];     // room => index in $out of the sheet being filled
        foreach ($pages as $p) {
            if (!$p['reappear']) {
                $out[] = $p;
                continue;
            }
            // The sheet names the programmes; the papers differ from day to day.
            foreach ($p['groups'] as &$g) {
                $g['program'] = DutyService::reappearParts($g['program'])[0];
            }
            unset($g);
            $p['days'] = [['s' => $p['s'], 'day' => $p['day']]];
            $fits = !$p['overflow'];
            $i = $open[$p['room']] ?? null;
            $each($p, function ($ri, $c, $d, $cell) use (&$fits, $seat, $out, $i): void {
                $there = $i !== null ? $out[$i]['rows'][$ri]['cells'][$c][$d] ?? null : null;
                $fits = $fits && $seat[$cell['roll']] !== false && ($there === null || $there['roll'] === $cell['roll']);
            });
            if ($i === null || !$fits || array_map(fn ($r) => [$r['desks'], $r['seats']], $p['rows']) !== array_map(fn ($r) => [$r['desks'], $r['seats']], $out[$i]['rows'])) {
                if ($fits || $i === null) {
                    $open[$p['room']] = count($out);
                }
                $out[] = $p;
                continue;
            }
            $each($p, function ($ri, $c, $d, $cell) use (&$out, $i): void {
                $out[$i]['rows'][$ri]['cells'][$c][$d] = $cell;
            });
            $out[$i]['groups'] = array_merge($out[$i]['groups'], $p['groups']);
            $out[$i]['days'] = array_merge($out[$i]['days'], $p['days']);
        }
        return $out;
    }

    /**
     * Seats in the saved seating, for SeatAllotter::planCycle().
     *
     * @return array{0:array, 1:array} class => list of [room index in $rooms, row, seat, desk]; roll number of a re-appear student => the same
     */
    public static function homes(array $overview, array $rooms): array
    {
        $master = [];
        $index = [];
        foreach ($rooms as $i => $r) {
            $master[mb_strtolower($r['label'])] = $r;
            $index[mb_strtolower($r['label'])] = $i;
        }
        $out = [];
        [$drawings, $homes] = self::drawings($overview, $master);
        $known = [];
        foreach ($drawings as $si => $list) {
            foreach ($list as $i => $drawing) {
                $ri = $index[mb_strtolower((string) $overview['slots'][$si]['rooms'][$i]['room'])] ?? null;
                foreach ($ri !== null ? $drawing['drawn']['rolls'] ?? [] : [] as $cell => $roll) {
                    $known[strtoupper($roll)] ??= array_map('intval', [$ri, ...explode('.', $cell)]);
                }
            }
        }
        foreach ($homes as $class => $list) {
            foreach ($list as $label => $cells) {
                if (!isset($index[$label])) {
                    unset($out[$class]);
                    continue 2;     // sits in a room no longer chosen
                }
                foreach ($cells as $c) {
                    $out[$class][] = [$index[$label], ...$c];
                }
            }
            sort($out[$class]);
        }
        return [$out, $known];
    }

    /**
     * Draw every room of every session, the largest session first, each class on the seats it already has.
     *
     * @return array{0:array, 1:array} [session index => room index => {groups, drawn, plain}, class => room label => cells [row, seat, desk]]
     */
    private static function drawings(array $overview, array $master): array
    {
        $papers = [];       // class => papers of the cycle
        $order = [];
        foreach ($overview['slots'] as $si => $s) {
            if (empty($s['has_seating'])) {
                continue;
            }
            $order[$si] = 0;
            foreach ($s['rooms'] as $room) {
                foreach (self::roomGroups($room) as $g) {
                    if (DutyService::reappearParts($g['program'])) {
                        continue;
                    }
                    $order[$si] += $g['students'];
                    foreach ($g['codes'] as $code) {
                        $papers[DutyService::programKey($g['program'], $g['semester'])][$si . '#' . strtoupper((string) $code)] = true;
                    }
                }
            }
        }
        // Sessions with saved seats first: the others follow them.
        uksort($order, fn ($a, $b) => [empty($overview['slots'][$a]['rooms'][0]['seat_map']), -$order[$a], $a] <=> [empty($overview['slots'][$b]['rooms'][0]['seat_map']), -$order[$b], $b]);
        $out = [];
        $homes = [];
        foreach (array_keys($order) as $si) {
            foreach ($overview['slots'][$si]['rooms'] as $i => $room) {
                $label = mb_strtolower((string) $room['room']);
                $groups = self::roomGroups($room);
                $plannerRoom = self::plannerRoom($room, $master[$label] ?? null);
                $entries = [];
                $keep = [];
                $extra = [];    // re-appear groups: other students every day, drawn around the classes
                foreach ($groups as $g => $grp) {
                    if (DutyService::reappearParts($grp['program'])) {
                        $extra[$g] = true;
                    }
                    $class = DutyService::programKey($grp['program'], $grp['semester']);
                    $own = '=' . ($grp['program'] !== '' ? $class : '#' . $g);
                    // Several papers of one class in the room: who writes which is not known, so only the class itself is kept apart.
                    $today = count($grp['codes']) === 1 ? [$own, $si . '#' . strtoupper((string) $grp['codes'][0])] : [$own];
                    $entries[] = ['program' => $grp['program'], 'semester' => $grp['semester'], 'course_code' => '', 'student_count' => $grp['students'],
                        'papers' => $grp['program'] !== '' && !isset($extra[$g]) ? array_merge([$own], array_keys($papers[$class] ?? [])) : $today, 'today' => $today];
                    if ($grp['program'] !== '' && isset($homes[$class][$label])) {
                        $keep[$g] = $homes[$class][$label];
                    }
                }
                // The classes alone first, so that their seats do not depend on who re-appears that day.
                $regular = array_map(fn ($e, $g) => isset($extra[$g]) ? ['student_count' => 0] + $e : $e, $entries, array_keys($entries));
                $counts = [];
                foreach ($groups as $grp) {
                    $counts[DutyService::programKey($grp['program'], $grp['semester'])] = $grp['students'];
                }
                $saved = !empty($room['seat_map']) && count($counts) === count($groups) ? SeatAllotter::drawMap($room['seat_map'], $counts, $plannerRoom) : null;
                $drawn = $saved ?? SeatAllotter::drawRoom($regular, $plannerRoom, $keep);
                if ($extra && $saved === null) {
                    $keep = [];
                    foreach ($drawn['rows'] as $r => $row) {
                        foreach ($row['cols'] as $c => $col) {
                            foreach ($col as $d => $g) {
                                if ($g !== null) {
                                    $keep[$g][] = [$r, $c, $d];
                                }
                            }
                        }
                    }
                    $drawn = SeatAllotter::drawRoom($entries, $plannerRoom, $keep);
                }
                $cells = [];
                foreach ($drawn['rows'] as $r => $row) {
                    foreach ($row['cols'] as $c => $col) {
                        foreach ($col as $d => $g) {
                            if ($g !== null && !isset($extra[$g]) && $groups[$g]['program'] !== '') {
                                $cells[DutyService::programKey($groups[$g]['program'], $groups[$g]['semester'])][] = [$r, $c, $d];
                            }
                        }
                    }
                }
                foreach ($cells as $class => $list) {
                    if (count($list) > count($homes[$class][$label] ?? [])) {
                        $homes[$class][$label] = $list;
                    }
                }
                $out[$si][$i] = ['groups' => $groups, 'drawn' => $drawn, 'plain' => !isset($master[$label])];
            }
        }
        return [$out, $homes];
    }

    /** The room as the allotter takes it: its desk rows, or rows of single desks when it is not in Admin > Rooms & Capacity. */
    private static function plannerRoom(array $room, ?array $master): array
    {
        $students = (int) $room['students'];
        if ($master === null) {
            $rows = [];
            for ($left = max(1, $students); $left > 0; $left -= self::PLAIN_ROW_DESKS) {
                $rows[] = [min(self::PLAIN_ROW_DESKS, $left), 1];
            }
            $n = array_sum(array_column($rows, 0));
            return ['rows' => $rows, 'desks' => $n, 'capacity' => $n, 'picked' => null];
        }
        // A room seated beyond its set capacity (by hand) still shows everyone it can.
        $seats = !empty($master['rows']) ? RoomService::layoutSeats($master['rows']) : (int) $master['capacity'];
        if (empty($master['picked']) && $students > (int) $master['capacity']) {
            $master['capacity'] = min($seats, $students);
        }
        return $master;
    }

    /**
     * Roll list for several papers of one class in one room: everyone on the papers' own lists, in the order of the
     * programme's list; the whole programme's list as well when a paper has no list of its own.
     */
    private static function joinedPool(array $pools, array $g): array
    {
        $full = $pools[RollService::poolKey($g['program'], $g['semester'])] ?? [];
        $own = [];
        $all = true;
        foreach ($g['codes'] as $code) {
            $list = $pools[RollService::poolKey($g['program'], $g['semester'], $code)] ?? null;
            $all = $all && $list !== null;
            foreach ($list ?? [] as $x) {
                $own[$x['roll']] ??= $x;
            }
        }
        $out = [];
        foreach ($full as $x) {
            if (!$own || !$all || isset($own[$x['roll']])) {
                $out[] = $x;
                unset($own[$x['roll']]);
            }
        }
        return array_merge($out, array_values($own));
    }

    /** @param array{groups:list<array>, drawn:array, plain:bool} $drawing */
    private static function roomPage(array $s, array $room, array $drawing, array $pools, array &$next): array
    {
        ['groups' => $groups, 'drawn' => $drawn, 'plain' => $plain] = $drawing;
        $students = (int) $room['students'];
        // Roll list of each group: the paper's own list (electives), else the programme's.
        $poolOf = [];
        foreach ($groups as $i => $g) {
            $own = count($g['codes']) === 1 ? RollService::poolKey($g['program'], $g['semester'], $g['codes'][0]) : null;
            $poolOf[$i] = $own !== null && isset($pools[$own]) ? $own : RollService::poolKey($g['program'], $g['semester']);
            if ($re = DutyService::reappearParts($g['program'])) {
                $poolOf[$i] = RollService::poolKey($re[0], $g['semester'], RollService::REAPPEAR . $re[1]);
            } elseif (count($g['codes']) > 1 && ($joined = self::joinedPool($pools, $g))) {
                $poolOf[$i] .= implode('+', $g['codes']);
                $pools[$poolOf[$i]] = $joined;
            }
        }
        $serial = [];   // group => seats given in this room
        $legend = [];
        foreach ($groups as $i => $g) {
            $legend[$i] = $g + ['tag' => self::tag($i), 'colour' => self::COLOURS[$i % count(self::COLOURS)], 'seated' => 0, 'rolls' => [], 'has_list' => isset($pools[$poolOf[$i]])];
        }
        $saved = [];
        foreach ($groups as $i => $g) {
            if (DutyService::reappearParts($g['program'])) {
                $saved += self::savedRolls($drawn, $i, $pools[$poolOf[$i]] ?? []);
            }
        }
        $take = function (int $gi, ?string $known = null) use (&$next, &$serial, &$legend, $poolOf, $pools): string {
            if ($known !== null) {
                $legend[$gi]['seated']++;
                $legend[$gi]['rolls'][] = $known;
                return $known;
            }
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
        foreach ($drawn['rows'] as $ri => $row) {
            $cells = array_fill(0, $row['seats'], array_fill(0, $row['desks'], null));
            for ($c = 0; $c < $row['seats']; $c++) {
                for ($d = 0; $d < $row['desks']; $d++) {
                    $gi = $row['cols'][$c][$d];
                    if ($gi === null) {
                        continue;
                    }
                    $cells[$c][$d] = ['roll' => $take($gi, $saved["{$ri}.{$c}.{$d}"] ?? null), 'g' => $gi];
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
        if ($re = DutyService::reappearParts($g['program'])) {
            return 'RE-' . $re[1];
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

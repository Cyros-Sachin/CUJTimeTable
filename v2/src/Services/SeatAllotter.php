<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Who sits where, for a whole exam cycle and for one session of it.
 *
 * - A class keeps its rooms and seats for all its papers (planCycle). Classes that write a common paper
 *   on any day are kept apart from the start, so the seats are good for every day. Only when a session
 *   cannot be seated that way is a class moved for it; planCycle() reports it.
 * - A class (programme + semester + paper) is seated continuously: seat after seat and room after
 *   room until everyone in it has a seat. Another class only starts when the class is finished, or on
 *   the seats it cannot use (beside a student of the same paper).
 * - All students of a department sit in one centre. Centres are tried in room order; a department
 *   already placed in an earlier session keeps its centre when it fits. Only when the ticked rooms
 *   cannot take every department whole is one split, by whole classes first; planSession() reports it.
 * - Re-appear students seated along with regular ones ($extras) come last, on the seats left free, by the same
 *   rules; the regular classes do not move for them.
 * - Students of one paper never sit side by side at a desk (a seat kept empty separates them).
 */
class SeatAllotter
{
    private const MAX_NODES = 4000;     // search steps for the centres of one session
    private const MAX_TRIES = 60;       // full trial seatings of one session

    /**
     * Plan the sessions $todo of a cycle, the largest first; every class gets its seats once and keeps them.
     *
     * @param array<string,list<array>> $sessions session key => exam entries, for all sessions of the cycle
     * @param list<string> $todo   session keys to plan
     * @param list<array>  $rooms  chosen rooms, in fill order
     * @param array<string,list<array{0:int,1:int,2:int,3:int}>> $homes seats classes already have (sessions kept as they are): class => [room index, row, seat, desk]
     * @param array<string,list<array>> $extras session key => entries seated after the classes, for that session only
     * @return array<string,array> session key => planSession() result + 'moved': classes not in their usual rooms
     */
    public static function planCycle(array $sessions, array $todo, array $rooms, array $homes = [], array $extras = []): array
    {
        $classes = [];
        $papers = [];       // class => papers of the whole cycle
        foreach ($sessions as $k => $entries) {
            $classes[$k] = self::classes($entries, (string) $k);
            foreach ($classes[$k] as $c) {
                $key = self::classKey($c);
                $papers[$key] = array_values(array_unique(array_merge($papers[$key] ?? [], $c['papers'])));
            }
        }
        $size = fn (string $k): int => array_sum(array_column($classes[$k] ?? [], 'student_count'));
        $order = array_values($todo);
        usort($order, fn ($a, $b) => [$size($b), $a] <=> [$size($a), $b]);
        $prefer = [];
        $out = [];
        foreach ($order as $k) {
            $day = $classes[$k] ?? [];
            $cycle = array_map(fn ($c) => ['papers' => $papers[self::classKey($c)]] + $c, $day);
            $best = null;
            // Usual seats first; then a new plan for the day alone, at last paper by paper.
            foreach ([[$cycle, true], [$day, true], [$cycle, false], [$day, false], [$sessions[$k] ?? [], false]] as [$entries, $keep]) {
                $plan = self::planSession($entries, $rooms, $prefer, $keep ? $homes : []);
                $left = array_sum(array_column($plan['unseated'], 'students'));
                if ($best === null || $left < $best[0]) {
                    $best = [$left, $plan, $keep];
                }
                if ($left === 0) {
                    break;
                }
            }
            [, $plan, $kept] = $best;
            $prefer += $plan['centres'];
            $plan['moved'] = [];
            foreach ($day as $c) {
                $key = self::classKey($c);
                $cells = $plan['cells'][$key] ?? [];
                if (isset($homes[$key])) {
                    $usual = array_count_values(array_column(array_slice($homes[$key], 0, count($cells)), 0));
                    $now = array_count_values(array_column($cells, 0));
                    if (array_filter($usual, fn ($n, $ri) => ($now[$ri] ?? 0) < $n, ARRAY_FILTER_USE_BOTH)) {
                        $plan['moved'][] = ['program' => $c['program'], 'semester' => $c['semester']];
                    }
                }
                if ($cells && (!isset($homes[$key]) || ($kept && count($cells) > count($homes[$key])))) {
                    $homes[$key] = $cells;
                }
            }
            $out[$k] = !empty($extras[$k]) ? self::addExtras($plan, $day, self::classes($extras[$k], (string) $k), $rooms, $prefer) : $plan;
        }
        return $out;
    }

    /** Seat $extras on the free seats of a finished plan. */
    private static function addExtras(array $plan, array $day, array $extras, array $rooms, array $prefer): array
    {
        $new = self::planSession(array_merge($day, $extras), $rooms, $prefer, $plan['cells'], true);
        // The classes keep their place in each room's list (the drawing follows it); extras go behind them.
        $before = array_column($plan['rooms'], 4, 0);
        foreach ($new['rooms'] as &$room) {
            $list = [];
            foreach (array_merge($before[$room[0]] ?? [], $room[4]) as $p) {
                $list[self::classKey($p)] ??= $p;
            }
            foreach ($room[4] as $p) {
                $list[self::classKey($p)]['students'] = $p['students'];
            }
            $room[4] = array_values($list);
        }
        unset($room);
        return ['moved' => $plan['moved']] + $new;
    }

    /** Entries of a session joined per class (programme + semester); `papers` are the session's papers of the class. */
    private static function classes(array $entries, string $session): array
    {
        $out = [];
        foreach ($entries as $e) {
            $key = self::classKey($e);
            $code = strtoupper(trim((string) $e['course_code']));
            $out[$key] ??= ['program' => trim((string) $e['program']), 'semester' => (int) $e['semester'], 'department' => $e['department'] ?? '',
                'codes' => [], 'student_count' => 0, 'papers' => ['=' . $key]];
            $out[$key]['student_count'] += (int) $e['student_count'];
            if ($code !== '') {
                $out[$key]['codes'][] = $code;
                $out[$key]['papers'][] = $session . '#' . $code;
            }
        }
        foreach ($out as &$c) {
            $c['course_code'] = implode(' / ', $c['codes']);
            $c['today'] = $c['papers'];
        }
        unset($c);
        return array_values($out);
    }

    private static function classKey(array $e): string
    {
        return DutyService::programKey((string) $e['program'], (int) $e['semester']);
    }

    /**
     * @param list<array> $entries exam entries of the session (program, semester, course_code, student_count, optional department,
     *                             optional codes, papers = what keeps two groups apart, today = the papers of this session only)
     * @param list<array> $rooms   chosen rooms, in fill order
     * @param array<string,string> $prefer department => centre key of earlier sessions
     * @param array<string,list<array>> $homes seats classes keep, see planCycle()
     * @param bool $settled the seats in $homes are a finished plan: keep them all, and fill the rooms in use with the most free seats first
     * @return array{rooms:list<array>, unseated:list<array>, split:list<array>, centres:array<string,string>, cells:array<string,list<array>>}
     *   rooms: seating specs for DutyService::replaceSeating(); cells: class => [room index, row, seat, desk]
     */
    public static function planSession(array $entries, array $rooms, array $prefer = [], array $homes = [], bool $settled = false): array
    {
        $groups = self::groups($entries);
        // Classes that already have seats keep them; only the others (and extra students) are placed below.
        $fixed = [];        // room index => cells [row, seat, desk, group]
        $byRoom = [];       // group => room index => cells
        foreach ($groups as $g => $grp) {
            foreach (array_slice($homes[$grp['key']] ?? [], 0, $grp['n']) as [$ri, $r, $s, $d]) {
                $byRoom[$g][$ri][] = [$r, $s, $d];
            }
        }
        foreach ($byRoom as $g => $list) {
            $try = $fixed;
            foreach ($list as $ri => $cells) {
                $try[$ri] = isset($rooms[$ri]) ? self::hold($groups, $rooms[$ri], $try[$ri] ?? [], $g, $cells, !$settled) : null;
                if ($try[$ri] === null) {
                    continue 2;     // the seats are gone, or beside someone with the same paper today
                }
            }
            $fixed = $try;
            $groups[$g]['n'] -= array_sum(array_map('count', $list));
            $prefer[$groups[$g]['department']] = self::centreKey($rooms[array_key_first($list)]);
        }
        foreach ($fixed as $ri => $cells) {
            $rooms[$ri]['taken'] = $cells;
        }
        $byCentre = [];     // centre key => room indexes
        foreach ($rooms as $ri => $r) {
            $byCentre[self::centreKey($r)][] = $ri;
        }
        if ($settled) {
            foreach ($byCentre as &$ris) {
                usort($ris, fn ($a, $b) => [empty($fixed[$a]), -self::free($rooms[$a]), $a] <=> [empty($fixed[$b]), -self::free($rooms[$b]), $b]);
            }
            unset($ris);
        }
        $assign = count($byCentre) > 1 ? self::assignCentres($groups, $rooms, $byCentre, $prefer)
            : ['whole' => [array_key_first($byCentre) => array_keys($groups)], 'rest' => []];

        // Whole departments first, then whoever is left over in the seats that remain.
        $placed = [];       // room index => cells [row, seat, desk, group] in seating order
        $left = array_column($groups, 'n');
        $spare = [];
        foreach ($byCentre as $ck => $ris) {
            $whole = $assign['whole'][$ck] ?? [];
            [$p, $l] = self::fillCentre($groups, $rooms, $ris, $whole, $left);
            foreach ($p as $ri => $list) {
                $placed[$ri] = $list;
            }
            foreach ($l as $g => $n) {
                $left[$g] = $n;
            }
            $spare[$ck] = array_sum(array_map(fn ($ri) => self::free($rooms[$ri]), $ris)) - array_sum(array_map('count', $p));
        }
        $rest = array_values(array_filter(array_keys($groups), fn ($g) => $left[$g] > 0));
        if ($rest && count($byCentre) > 1) {
            arsort($spare);
            foreach (array_keys($spare) as $ck) {
                $rest = array_values(array_filter($rest, fn ($g) => $left[$g] > 0));
                if (!$rest) {
                    break;
                }
                // Refill this centre: its own departments keep priority, the left-over ones follow.
                $here = [];
                foreach ($byCentre[$ck] as $ri) {
                    foreach ($placed[$ri] ?? [] as [, , , $g]) {
                        $here[$g] = ($here[$g] ?? 0) + 1;
                    }
                }
                $want = $here;
                foreach ($rest as $g) {
                    $want[$g] = ($want[$g] ?? 0) + $left[$g];
                }
                $own = array_keys($here);
                [$p, $l] = self::fillCentre($groups, $rooms, $byCentre[$ck], $own, $want, array_values(array_diff($rest, $own)));
                $ownLost = array_filter($own, fn ($g) => $want[$g] - ($l[$g] ?? 0) < $here[$g]);
                if ($ownLost) {
                    continue;
                }
                foreach ($byCentre[$ck] as $ri) {
                    unset($placed[$ri]);
                }
                foreach ($p as $ri => $list) {
                    $placed[$ri] = $list;
                }
                foreach ($want as $g => $n) {
                    $left[$g] -= $n - $l[$g] - ($here[$g] ?? 0);
                }
            }
        }
        if (array_sum($left) > 0 && count($byCentre) > 1) {
            // Everyone seated comes before departments kept whole.
            [$p, $l] = self::fillCentre($groups, $rooms, array_keys($rooms), array_keys($groups), array_column($groups, 'n'));
            if (array_sum($l) < array_sum($left)) {
                $placed = $p;
                $left = $l;
            }
        }
        foreach ($fixed as $ri => $cells) {
            sort($cells);
            $placed[$ri] = array_merge($cells, $placed[$ri] ?? []);
        }
        ksort($placed);

        $out = [];
        $where = [];        // department => centre key => students
        $cells = [];        // class => seats
        foreach ($placed as $ri => $seats) {
            if (!$seats) {
                continue;
            }
            $list = [];     // group => students, in seating order
            foreach ($seats as [$r, $s, $d, $g]) {
                $list[$g] = ($list[$g] ?? 0) + 1;
                $cells[$groups[$g]['key']][] = [$ri, $r, $s, $d];
            }
            $room = $rooms[$ri];
            $programs = [];
            $codes = [];
            foreach ($list as $g => $n) {
                $grp = $groups[$g];
                $pk = DutyService::programKey($grp['program'], $grp['semester']);
                $programs[$pk] ??= ['program' => $grp['program'], 'semester' => $grp['semester'], 'students' => 0];
                $programs[$pk]['students'] += $n;
                // Only codes the seating can store as they are (combined "A / B" codes are left out).
                foreach ($grp['codes'] as $code) {
                    if ($code !== '' && DutyService::splitCodes($code) === [$code]) {
                        $codes[$code] = true;
                    }
                }
                $ck = self::centreKey($room);
                $where[$grp['department']][$ck] = ($where[$grp['department']][$ck] ?? 0) + $n;
            }
            $out[] = [$room['label'], count($seats), implode(', ', array_keys($codes)), $room['centre'], array_values($programs), (string) ($room['floor'] ?? '')];
        }
        $names = [];
        foreach ($rooms as $r) {
            $names[self::centreKey($r)] ??= (string) $r['centre'];
        }
        $split = [];
        $centres = [];
        foreach ($where as $dept => $list) {
            arsort($list);
            $centres[$dept] = (string) array_key_first($list);
            if (count($list) > 1) {
                $split[] = ['department' => (string) $dept, 'centres' => array_map(fn ($ck, $n) => ['centre' => $names[$ck], 'students' => $n], array_keys($list), $list)];
            }
        }
        $unseated = [];
        foreach ($groups as $g => $grp) {
            if ($left[$g] > 0) {
                $unseated[] = ['program' => $grp['program'], 'semester' => $grp['semester'], 'course_code' => $grp['code'], 'students' => $left[$g]];
            }
        }
        return ['rooms' => $out, 'unseated' => $unseated, 'split' => $split, 'centres' => $centres, 'cells' => array_map(function ($c) {
            sort($c);
            return $c;
        }, $cells)];
    }

    /**
     * Seat known numbers of students in one room, for the drawing of a saved seating.
     *
     * @param array<int,list<array{0:int,1:int,2:int}>> $keep entry index => [row, seat, desk] it has in the other sessions
     * @return array{rows:list<array>, left:array<int,int>} rows: {desks, seats, cols: per seat, per desk the entry index or null}
     */
    public static function drawRoom(array $entries, array $room, array $keep = []): array
    {
        $cycle = self::groups($entries);
        $best = null;
        $try = function (array $groups, array $order, array $fixed = [], bool $spread = false, ?int $later = null) use (&$best, $room): bool {
            $left = array_column($groups, 'n');
            foreach ($fixed as $cell) {
                $left[$cell[3]]--;
            }
            $started = [];
            $cells = $spread ? self::spreadRoom($groups, $room, $left) : self::fillRoom($groups, ['taken' => $fixed] + $room, $order, $left, $started, $later);
            if ($best === null || array_sum($left) < array_sum($best[1])) {
                $best = [array_merge($fixed, $cells), $left];
            }
            return array_sum($left) === 0;
        };
        $fixed = [];
        foreach ($keep as $g => $cells) {
            $fixed = self::hold($cycle, $room, $fixed, $g, array_slice($cells, 0, $cycle[$g]['n'])) ?? $fixed;
        }
        $today = array_map(fn ($g) => ['papers' => $g['today']] + $g, $cycle);
        $done = $try($cycle, array_keys($cycle), $fixed) || $try($today, array_keys($cycle), $fixed);
        if (!$done && $fixed) {
            // Keep the usual seats while any order of the others fits around them.
            foreach (self::orders($today, array_keys($today)) as $order) {
                if ($done = $try($today, $order, $fixed) || $try($today, $order, $fixed, false, 0)) {
                    break;
                }
            }
        }
        // The saved order (it repeats the allotment), then orders that suit a seating made by hand.
        foreach ($done ? [] : [$cycle, $today] as $groups) {
            foreach (array_merge([array_keys($groups)], self::orders($groups, array_keys($groups))) as $order) {
                if ($done = $try($groups, $order)) {
                    break 2;
                }
            }
        }
        if (!$done) {
            $try($today, [], [], true);
        }
        $rows = [];
        foreach (RoomService::seatRows($room) as [$desks, $seats]) {
            $rows[] = ['desks' => $desks, 'seats' => $seats, 'cols' => array_fill(0, $seats, array_fill(0, $desks, null))];
        }
        foreach ($best[0] as [$ri, $c, $d, $g]) {
            $rows[$ri]['cols'][$c][$d] = $g;
        }
        return ['rows' => $rows, 'left' => $best[1]];
    }

    // ---- Seats ---------------------------------------------------------------------------

    private static function groups(array $entries): array
    {
        $groups = [];
        foreach (array_values($entries) as $i => $e) {
            $code = strtoupper(trim((string) $e['course_code']));
            $program = trim((string) $e['program']);
            $groups[] = ['program' => $program, 'semester' => (int) $e['semester'], 'code' => $code, 'codes' => $e['codes'] ?? [$code], 'key' => self::classKey($e),
                'papers' => $e['papers'] ?? [$code !== '' ? $code : '#' . $i], 'today' => $e['today'] ?? $e['papers'] ?? [$code !== '' ? $code : '#' . $i],
                'n' => max(0, (int) $e['student_count']), 'department' => trim((string) ($e['department'] ?? '')) ?: $program];
        }
        return $groups;
    }

    /** Seats of a room not yet taken by classes that keep their seats. */
    private static function free(array $room): int
    {
        return (int) $room['capacity'] - count($room['taken'] ?? []);
    }

    /** Add the seats of $g to the seats held in a room; null when one is not there, is taken, or is beside the same paper today. */
    private static function hold(array $groups, array $room, array $held, int $g, array $cells, bool $check = true): ?array
    {
        $block = [];
        foreach (self::seats($room) as [$r, $s, $d, $b]) {
            $block["{$r}.{$s}.{$d}"] = $b;
        }
        $at = [];
        $used = [];
        foreach ($held as [$r, $s, $d, $h]) {
            $at["{$r}.{$s}.{$d}"] = true;
            $used[$block["{$r}.{$s}.{$d}"]][] = $h;
        }
        foreach ($cells as [$r, $s, $d]) {
            $k = "{$r}.{$s}.{$d}";
            if (!isset($block[$k]) || isset($at[$k])) {
                return null;
            }
            foreach ($used[$block[$k]] ?? [] as $h) {
                if ($check && array_intersect($groups[$h]['today'], $groups[$g]['today'])) {
                    return null;
                }
            }
            $at[$k] = true;
            $used[$block[$k]][] = $g;
            $held[] = [$r, $s, $d, $g];
        }
        return $held;
    }

    /** Is one of the papers of $grp already at this block? */
    private static function meets(array $used, array $grp): bool
    {
        foreach ($grp['papers'] as $p) {
            if (isset($used[$p])) {
                return true;
            }
        }
        return false;
    }

    private static function centreKey(array $room): string
    {
        return 'c:' . mb_strtolower(trim((string) ($room['centre'] ?? '')));
    }

    /**
     * Seats of a room in filling order: [row, seat, desk, block]. A block is a run of neighbouring used
     * seats at one desk. The first seat of every block comes first (row by row, down each seat column),
     * then the second seats, so a class runs on through the room without meeting itself.
     */
    private static function seats(array $room): array
    {
        $rows = RoomService::seatRows($room);
        $mask = RoomService::roomMask($room);
        $out = [];
        foreach ($rows as $ri => [$desks, $seats]) {
            for ($d = 0; $d < $desks; $d++) {
                $prev = null;
                $level = 0;
                $block = 0;
                foreach ($mask !== null ? $mask[$ri][$d] : range(0, $seats - 1) as $s) {
                    if ($prev !== null && $s > $prev + 1) {
                        $block++;
                        $level = 0;
                    }
                    $out[] = [$level, $ri, $s, $d, "{$ri}.{$d}.{$block}"];
                    $level++;
                    $prev = $s;
                }
            }
        }
        sort($out);
        return array_map(fn ($x) => array_slice($x, 1), $out);
    }

    /**
     * Fill one room. The class being seated goes on as long as it can; then the classes already
     * started, then the next one of $order. With $later (blocks in the rooms still to come), a paper
     * that needs every block left for it goes first, so that it is not left without seats at the end.
     * Updates $left and $started; returns [row, seat, desk, group].
     */
    private static function fillRoom(array $groups, array $room, array $order, array &$left, array &$started, ?int $later = null): array
    {
        $cells = [];
        $used = [];         // block => papers there
        $current = null;
        $todo = 0;
        foreach ($order as $g) {
            $todo += $left[$g];
        }
        $seats = self::seats($room);
        if (!empty($room['taken'])) {
            $at = [];
            foreach ($room['taken'] as [$r, $s, $d, $g]) {
                $at["{$r}.{$s}.{$d}"] = $g;
            }
            foreach ($seats as $i => [$r, $s, $d, $block]) {
                if (isset($at["{$r}.{$s}.{$d}"])) {
                    $used[$block] = ($used[$block] ?? []) + array_fill_keys($groups[$at["{$r}.{$s}.{$d}"]]['papers'], true);
                    unset($seats[$i]);
                }
            }
            $seats = array_values($seats);
        }
        foreach ($seats as $at => [$ri, $s, $d, $block]) {
            if ($todo <= 0) {
                break;
            }
            $pick = null;
            $urgent = $later === null ? [] : self::urgent($groups, $order, $left, $used, array_slice($seats, $at), $block, $later);
            if ($urgent && $current !== null && in_array($current, $urgent, true)) {
                $urgent = [$current];
            }
            foreach ([$urgent, $current === null ? [] : [$current], $started, $order] as $list) {
                foreach ($list as $g) {
                    if ($left[$g] > 0 && !self::meets($used[$block] ?? [], $groups[$g])) {
                        $pick = $g;
                        break 2;
                    }
                }
            }
            if ($pick === null) {
                continue;
            }
            $current = $pick;
            if (!in_array($pick, $started, true)) {
                $started[] = $pick;
            }
            $left[$pick]--;
            $todo--;
            $used[$block] = ($used[$block] ?? []) + array_fill_keys($groups[$pick]['papers'], true);
            $cells[] = [$ri, $s, $d, $pick];
        }
        return $cells;
    }

    /** Classes whose paper needs every block still open to it (blocks of $seats without it, and $later more), and may sit at $block. */
    private static function urgent(array $groups, array $order, array $left, array $used, array $seats, string $block, int $later): array
    {
        $need = [];
        foreach ($order as $g) {
            if ($left[$g] > 0) {
                foreach ($groups[$g]['papers'] as $p) {
                    $need[$p] = ($need[$p] ?? 0) + $left[$g];
                }
            }
        }
        $need = array_filter($need, fn ($n) => $n >= $later);
        if (!$need) {
            return [];
        }
        $open = array_unique(array_column($seats, 3));
        $slack = [];
        foreach ($need as $paper => $n) {
            if (isset($used[$block][$paper])) {
                continue;
            }
            $free = $later + count(array_filter($open, fn ($b) => !isset($used[$b][$paper])));
            if ($n >= $free) {
                $slack[$paper] = $free - $n;
            }
        }
        asort($slack);
        $out = [];
        foreach (array_keys($slack) as $paper) {
            foreach ($order as $g) {
                if ($left[$g] > 0 && in_array((string) $paper, $groups[$g]['papers'], true) && !self::meets($used[$block] ?? [], $groups[$g])) {
                    $out[] = $g;
                }
            }
        }
        return $out;
    }

    /** Largest paper first, each on the desks with the most free seats: seats everyone whenever that is possible at all. */
    private static function spreadRoom(array $groups, array $room, array &$left): array
    {
        $free = [];
        foreach (self::seats($room) as $seat) {
            $free[$seat[3]][] = $seat;
        }
        // Groups with a common paper count as one paper.
        $papers = [];
        foreach ($groups as $g => $grp) {
            $join = [$g];
            foreach ($papers as $i => $list) {
                if (array_filter($list, fn ($x) => (bool) array_intersect($groups[$x]['papers'], $grp['papers']))) {
                    $join = array_merge($list, $join);
                    unset($papers[$i]);
                }
            }
            $papers[] = $join;
        }
        uasort($papers, fn ($a, $b) => array_sum(array_map(fn ($g) => $groups[$g]['n'], $b)) <=> array_sum(array_map(fn ($g) => $groups[$g]['n'], $a)));
        $cells = [];
        foreach ($papers as $list) {
            uasort($free, fn ($a, $b) => count($b) <=> count($a));
            foreach (array_keys($free) as $block) {
                $g = null;
                foreach ($list as $x) {
                    if ($left[$x] > 0) {
                        $g = $x;
                        break;
                    }
                }
                if ($g === null) {
                    break;
                }
                if ($free[$block]) {
                    [$ri, $s, $d] = array_shift($free[$block]);
                    $cells[] = [$ri, $s, $d, $g];
                    $left[$g]--;
                }
            }
        }
        return $cells;
    }

    /** Orders to start new classes in: department by department, by size of the paper, by size of the class. */
    private static function orders(array $groups, array $list): array
    {
        $dept = [];
        $paper = [];
        foreach ($list as $g) {
            $dept[$groups[$g]['department']] = ($dept[$groups[$g]['department']] ?? 0) + $groups[$g]['n'];
            foreach ($groups[$g]['papers'] as $p) {
                $paper[$p] = ($paper[$p] ?? 0) + $groups[$g]['n'];
            }
        }
        $by = function (callable $key) use ($list): array {
            usort($list, fn ($a, $b) => $key($a) <=> $key($b));
            return $list;
        };
        return [
            $by(fn ($g) => [-$dept[$groups[$g]['department']], $groups[$g]['department'], -$groups[$g]['n'], $g]),
            $by(fn ($g) => [-max(array_map(fn ($p) => $paper[$p], $groups[$g]['papers'])), -$groups[$g]['n'], $g]),
            $by(fn ($g) => [-$groups[$g]['n'], $g]),
        ];
    }

    /**
     * Fill the rooms of one centre with the classes $first, then $then.
     *
     * @return array{0:array<int,list<array>>, 1:array<int,int>} room => cells [row, seat, desk, group] in seating order; students left per group
     */
    private static function fillCentre(array $groups, array $rooms, array $ris, array $first, array $students, array $then = []): array
    {
        $best = null;
        $orders = self::orders($groups, $first);
        // Plain continuous filling first; with the look-ahead only when that leaves someone out.
        foreach (array_merge(array_map(fn ($o) => [$o, false], $orders), array_map(fn ($o) => [$o, true], $orders)) as [$order, $ahead]) {
            $order = array_merge($order, $then);
            $later = array_sum(array_map(fn ($ri) => RoomService::paperLimit($rooms[$ri]), $ris));
            $left = $students;
            $started = [];
            $placed = [];
            foreach ($ris as $ri) {
                $later -= RoomService::paperLimit($rooms[$ri]);
                $cells = self::fillRoom($groups, $rooms[$ri], $order, $left, $started, $ahead ? $later : null);
                if ($cells) {
                    $placed[$ri] = $cells;
                }
            }
            $rest = array_intersect_key($left, array_flip($order));
            // Everyone of $first must fit before anyone of $then counts.
            $score = [array_sum(array_intersect_key($rest, array_flip($first))), array_sum($rest)];
            if ($best === null || $score < $best[2]) {
                $best = [$placed, $rest, $score];
            }
            if ($score === [0, 0]) {
                break;
            }
        }
        return [$best[0], $best[1]];
    }

    // ---- Centres -------------------------------------------------------------------------

    /** Centre of each department; the departments (then classes) no centre can take whole are left in 'rest'. */
    private static function assignCentres(array $groups, array $rooms, array $byCentre, array $prefer): array
    {
        $units = [];
        foreach ($groups as $g => $grp) {
            $units[$grp['department']][] = $g;
        }
        $whole = array_fill_keys(array_keys($byCentre), []);
        $rest = self::place($groups, $rooms, $byCentre, $units, $prefer, $whole);
        if ($rest) {
            // Keep each class of a split department together where possible.
            $classes = [];
            foreach ($rest as $g) {
                $classes[DutyService::programKey($groups[$g]['program'], $groups[$g]['semester'])][] = $g;
            }
            $rest = self::place($groups, $rooms, $byCentre, $classes, [], $whole);
        }
        return ['whole' => $whole, 'rest' => $rest];
    }

    /**
     * Place units (lists of groups) whole in the centres, on top of what $whole already holds, leaving
     * as few units (then students) out as possible. Returns the groups left out.
     */
    private static function place(array $groups, array $rooms, array $byCentre, array $units, array $prefer, array &$whole): array
    {
        $size = fn (array $list): int => array_sum(array_map(fn ($g) => $groups[$g]['n'], $list));
        $keys = array_keys($units);
        usort($keys, fn ($a, $b) => [$size($units[$b]), (string) $a] <=> [$size($units[$a]), (string) $b]);
        $seats = [];
        $limit = [];
        foreach ($byCentre as $ck => $ris) {
            $seats[$ck] = array_sum(array_map(fn ($ri) => self::free($rooms[$ri]), $ris));
            $limit[$ck] = array_sum(array_map(fn ($ri) => RoomService::paperLimit($rooms[$ri]), $ris));
        }
        // Quick check on seats and on seats per paper; the full trial seating follows for a finished choice.
        $fits = function (string $ck, array $list) use ($groups, $seats, $limit, $size): bool {
            $paper = [];
            foreach ($list as $g) {
                foreach ($groups[$g]['papers'] as $p) {
                    $paper[$p] = ($paper[$p] ?? 0) + $groups[$g]['n'];
                }
            }
            return $size($list) <= $seats[$ck] && (!$paper || max($paper) <= $limit[$ck]);
        };
        $students = array_column($groups, 'n');
        $best = null;       // [[units out, students out], assignment, groups out]
        $nodes = self::MAX_NODES;
        $tries = self::MAX_TRIES;
        $search = function (int $i, array $now, array $out, int $unitsOut) use (&$search, &$best, &$nodes, &$tries, $keys, $units, $prefer, $byCentre, $fits, $size, $groups, $rooms, $students): bool {
            if ($nodes-- <= 0 || $tries <= 0) {
                return true;
            }
            if ($best !== null && [$unitsOut, $size($out)] >= $best[0]) {
                return false;
            }
            if ($i === count($keys)) {
                $tries--;
                foreach ($now as $ck => $list) {
                    if ($list && array_sum(self::fillCentre($groups, $rooms, $byCentre[$ck], $list, $students)[1]) > 0) {
                        return false;
                    }
                }
                $best = [[$unitsOut, $size($out)], $now, $out];
                return $unitsOut === 0;
            }
            $centres = array_keys($byCentre);
            $first = $prefer[$keys[$i]] ?? null;
            if ($first !== null && isset($byCentre[$first])) {
                $centres = array_values(array_unique(array_merge([$first], $centres)));
            }
            foreach ($centres as $ck) {
                $list = array_merge($now[$ck], $units[$keys[$i]]);
                if ($fits($ck, $list) && $search($i + 1, array_replace($now, [$ck => $list]), $out, $unitsOut)) {
                    return true;
                }
            }
            return $search($i + 1, $now, array_merge($out, $units[$keys[$i]]), $unitsOut + 1);
        };
        $search(0, $whole, [], 0);
        if ($best === null) {
            return array_merge([], ...array_values($units));
        }
        $whole = $best[1];
        return $best[2];
    }
}

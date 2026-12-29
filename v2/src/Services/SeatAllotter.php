<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Who sits where in one session.
 *
 * - A class (programme + semester + paper) is seated continuously: seat after seat and room after
 *   room until everyone in it has a seat. Another class only starts when the class is finished, or on
 *   the seats it cannot use (beside a student of the same paper).
 * - All students of a department sit in one centre. Centres are tried in room order; a department
 *   already placed in an earlier session keeps its centre when it fits. Only when the ticked rooms
 *   cannot take every department whole is one split, by whole classes first; planSession() reports it.
 * - Students of one paper never sit side by side at a desk (a seat kept empty separates them).
 */
class SeatAllotter
{
    private const MAX_NODES = 4000;     // search steps for the centres of one session
    private const MAX_TRIES = 60;       // full trial seatings of one session

    /**
     * @param list<array> $entries exam entries of the session (program, semester, course_code, student_count, optional department)
     * @param list<array> $rooms   chosen rooms, in fill order
     * @param array<string,string> $prefer department => centre key of earlier sessions
     * @return array{rooms:list<array>, unseated:list<array>, split:list<array>, centres:array<string,string>}
     *   rooms: seating specs for DutyService::replaceSeating()
     */
    public static function planSession(array $entries, array $rooms, array $prefer = []): array
    {
        $groups = self::groups($entries);
        $byCentre = [];     // centre key => room indexes
        foreach ($rooms as $ri => $r) {
            $byCentre[self::centreKey($r)][] = $ri;
        }
        $assign = count($byCentre) > 1 ? self::assignCentres($groups, $rooms, $byCentre, $prefer)
            : ['whole' => [array_key_first($byCentre) => array_keys($groups)], 'rest' => []];

        // Whole departments first, then whoever is left over in the seats that remain.
        $placed = [];       // room index => list of [group, students] in seating order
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
            $spare[$ck] = array_sum(array_map(fn ($ri) => (int) $rooms[$ri]['capacity'], $ris)) - array_sum(array_map(fn ($list) => array_sum(array_column($list, 1)), $p));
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
                    foreach ($placed[$ri] ?? [] as [$g, $n]) {
                        $here[$g] = ($here[$g] ?? 0) + $n;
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
        ksort($placed);

        $out = [];
        $where = [];        // department => centre key => students
        foreach ($placed as $ri => $list) {
            if (!$list) {
                continue;
            }
            $room = $rooms[$ri];
            $programs = [];
            $codes = [];
            foreach ($list as [$g, $n]) {
                $grp = $groups[$g];
                $pk = DutyService::programKey($grp['program'], $grp['semester']);
                $programs[$pk] ??= ['program' => $grp['program'], 'semester' => $grp['semester'], 'students' => 0];
                $programs[$pk]['students'] += $n;
                // Only codes the seating can store as they are (combined "A / B" codes are left out).
                if ($grp['code'] !== '' && DutyService::splitCodes($grp['code']) === [$grp['code']]) {
                    $codes[$grp['code']] = true;
                }
                $ck = self::centreKey($room);
                $where[$grp['department']][$ck] = ($where[$grp['department']][$ck] ?? 0) + $n;
            }
            $out[] = [$room['label'], array_sum(array_column($list, 1)), implode(', ', array_keys($codes)), $room['centre'], array_values($programs), (string) ($room['floor'] ?? '')];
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
        return ['rooms' => $out, 'unseated' => $unseated, 'split' => $split, 'centres' => $centres];
    }

    /**
     * Seat known numbers of students in one room, for the drawing of a saved seating.
     *
     * @return array{rows:list<array>, left:array<int,int>} rows: {desks, seats, cols: per seat, per desk the entry index or null}
     */
    public static function drawRoom(array $entries, array $room): array
    {
        $groups = self::groups($entries);
        $left = array_column($groups, 'n');
        $best = null;
        // The saved order first (it repeats the allotment), then orders that suit a seating made by hand.
        foreach (array_merge([array_keys($groups)], self::orders($groups, array_keys($groups))) as $order) {
            $l = $left;
            $started = [];
            $cells = self::fillRoom($groups, $room, $order, $l, $started);
            if ($best === null || array_sum($l) < array_sum($best[1])) {
                $best = [$cells, $l];
            }
            if (array_sum($l) === 0) {
                break;
            }
        }
        if (array_sum($best[1]) > 0) {
            $l = $left;
            $cells = self::spreadRoom($groups, $room, $l);
            if (array_sum($l) < array_sum($best[1])) {
                $best = [$cells, $l];
            }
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
            $groups[] = ['program' => $program, 'semester' => (int) $e['semester'], 'code' => $code, 'paper' => $code !== '' ? $code : '#' . $i,
                'n' => max(0, (int) $e['student_count']), 'department' => trim((string) ($e['department'] ?? '')) ?: $program];
        }
        return $groups;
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
                    if ($left[$g] > 0 && !isset($used[$block][$groups[$g]['paper']])) {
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
            $used[$block][$groups[$pick]['paper']] = true;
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
                $need[$groups[$g]['paper']] = ($need[$groups[$g]['paper']] ?? 0) + $left[$g];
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
                if ($left[$g] > 0 && $groups[$g]['paper'] === (string) $paper) {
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
        $papers = [];
        foreach ($groups as $g => $grp) {
            $papers[$grp['paper']][] = $g;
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
            $paper[$groups[$g]['paper']] = ($paper[$groups[$g]['paper']] ?? 0) + $groups[$g]['n'];
        }
        $by = function (callable $key) use ($list): array {
            usort($list, fn ($a, $b) => $key($a) <=> $key($b));
            return $list;
        };
        return [
            $by(fn ($g) => [-$dept[$groups[$g]['department']], $groups[$g]['department'], -$groups[$g]['n'], $g]),
            $by(fn ($g) => [-$paper[$groups[$g]['paper']], $groups[$g]['paper'], -$groups[$g]['n'], $g]),
            $by(fn ($g) => [-$groups[$g]['n'], $g]),
        ];
    }

    /**
     * Fill the rooms of one centre with the classes $first, then $then.
     *
     * @return array{0:array<int,list<array{0:int,1:int}>>, 1:array<int,int>} room => [group, students] in seating order; students left per group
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
                $n = [];
                $later -= RoomService::paperLimit($rooms[$ri]);
                foreach (self::fillRoom($groups, $rooms[$ri], $order, $left, $started, $ahead ? $later : null) as $cell) {
                    $n[$cell[3]] = ($n[$cell[3]] ?? 0) + 1;
                }
                if ($n) {
                    $placed[$ri] = array_map(null, array_keys($n), array_values($n));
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
            $seats[$ck] = array_sum(array_map(fn ($ri) => (int) $rooms[$ri]['capacity'], $ris));
            $limit[$ck] = array_sum(array_map(fn ($ri) => RoomService::paperLimit($rooms[$ri]), $ris));
        }
        // Quick check on seats and on seats per paper; the full trial seating follows for a finished choice.
        $fits = function (string $ck, array $list) use ($groups, $seats, $limit, $size): bool {
            $paper = [];
            foreach ($list as $g) {
                $paper[$groups[$g]['paper']] = ($paper[$groups[$g]['paper']] ?? 0) + $groups[$g]['n'];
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

<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\HttpException;
use PDO;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Seating capacity inside the app: the master list of examination rooms (Admin > Rooms & Capacity),
 * the rooms chosen for each exam cycle, and the automatic seating allotment that fills them.
 *
 * Allotment rule (as in the Exam Branch's seating plans): students of one paper never share a desk,
 * so papers sit side by side ("Row 1 / Row 2"), unless a seat kept empty lies between them (a 3-seat
 * desk used as A _ C). A room holds at most paperLimit() students of any one paper. Rooms are filled in the master-list order; a group that has started
 * carries on into the next room before a new group is begun, so each programme stays together.
 */
class RoomService
{
    public const RULES = [
        'centre' => ['string', 'max:60'],
        'floor' => ['string', 'max:80'],
        'name' => ['string', 'max:60'],
        'desks' => ['int', 'min:1', 'max:1000'],
        'seats_per_desk' => ['int', 'min:1', 'max:10'],
        'capacity' => ['int', 'min:1', 'max:1000'],
        'notes' => ['string', 'max:200'],
        'is_active' => ['bool'],
        'sort_order' => ['int', 'min:0', 'max:100000'],
        'layout' => ['string', 'max:500'],
        'seat_mask' => ['string', 'max:20000'],
    ];
    public const TEMPLATE_HEADERS = ['Centre', 'Floor', 'Room / Class', 'Rows Layout', 'Desks', 'Seats per Desk', 'Seating Capacity', 'Notes'];
    public const MAX_LAYOUT_ROWS = 40;
    public const MAX_ROW_DESKS = 100;
    public const MAX_DESK_SEATS = 6;
    private const MAX_ROWS = 3000;
    private const MAX_SIZE = 5 * 1024 * 1024;

    // ---- Master list ---------------------------------------------------------------------

    public static function all(bool $activeOnly = false): array
    {
        $rows = Db::conn()->query(
            'SELECT * FROM exam_rooms' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, centre, floor, name'
        )->fetchAll();
        return array_map([self::class, 'cast'], $rows);
    }

    private static function cast(array $r): array
    {
        foreach (['id', 'desks', 'capacity', 'is_active', 'sort_order'] as $k) {
            $r[$k] = (int) $r[$k];
        }
        $r['seats_per_desk'] = $r['seats_per_desk'] !== null ? (int) $r['seats_per_desk'] : null;
        $r['layout'] = isset($r['layout']) && $r['layout'] !== '' ? $r['layout'] : null;   // migration 023
        $r['rows'] = $r['layout'] !== null ? (self::parseLayout($r['layout']) ?: null) : null;
        // Seats in the room (from the rows); capacity may be lower: the students the room is to take.
        $r['seats'] = $r['rows'] ? self::layoutSeats($r['rows']) : $r['capacity'];
        // Seats picked by hand (migration 024): per row, per desk, the seat positions in use.
        $r['seat_mask'] = isset($r['seat_mask']) && $r['seat_mask'] !== '' && $r['rows'] ? $r['seat_mask'] : null;
        $r['picked'] = $r['seat_mask'] !== null ? (self::parseSeatMask($r['seat_mask'], $r['rows']) ?: null) : null;
        if ($r['picked'] === null) {
            $r['seat_mask'] = null;
        }
        $r['label'] = self::label($r['centre'], $r['name']);
        $r['paper_limit'] = self::paperLimit($r);
        return $r;
    }

    /** The room as it appears in the seating: "DDE Room No. 02" (centre + room, unless the room already starts with the centre). */
    public static function label(string $centre, string $name): string
    {
        $centre = trim($centre);
        $name = trim($name);
        $label = $centre === '' || stripos($name, $centre) === 0 ? $name : $centre . ' ' . $name;
        return mb_substr($label, 0, DutyService::ROOM_NAME_MAX);
    }

    /**
     * Most students of one paper the room may take: one per desk, or one per block of neighbouring
     * seats where a desk has seats kept empty in between (a 3-seat desk used as A _ C takes two).
     */
    public static function paperLimit(array $room): int
    {
        $limit = min((int) $room['desks'], (int) $room['capacity']);
        // Only a desk of 3 or more seats can have an empty seat between two students.
        if (!empty($room['rows']) && max(array_column($room['rows'], 1)) >= 3) {
            $mask = self::roomMask($room);
            if ($mask !== null) {
                $limit = 0;
                foreach ($mask as $row) {
                    foreach ($row as $used) {
                        $limit += self::seatBlocks($used);
                    }
                }
            }
        }
        return max(1, $limit);
    }

    /** Seats in use when some are kept empty (picked by hand, or fewer students than seats); null = every seat. */
    public static function roomMask(array $room): ?array
    {
        if (!empty($room['picked'])) {
            return $room['picked'];
        }
        return !empty($room['rows']) && (int) $room['capacity'] < self::layoutSeats($room['rows'])
            ? self::seatMask($room['rows'], (int) $room['capacity']) : null;
    }

    /** Blocks of neighbouring used seats on a desk: [0,2] = 2, [0,1] = 1, [] = 0. */
    private static function seatBlocks(array $used): int
    {
        return count(array_filter($used, fn ($s) => !in_array($s - 1, $used, true)));
    }

    /**
     * Desk rows from text: items separated by comma, semicolon, plus or new line; each item is
     * "desks x seats" (one row) or "rows x desks x seats" (that many equal rows). "x", "X", "×" and "*"
     * all work. "2x7x2, 2x8x2" -> [[7,2],[7,2],[8,2],[8,2]]. Returns null for empty text, false when
     * the text is not in that form or out of range.
     *
     * @return list<array{0:int,1:int}>|null|false
     */
    public static function parseLayout(?string $text): array|null|false
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        $rows = [];
        foreach (preg_split('/[,;+\r\n]+/u', $text) ?: [] as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            if (!preg_match('/^(?:(\d+)\s*[x×*]\s*)?(\d+)\s*[x×*]\s*(\d+)$/iu', $item, $m)) {
                return false;
            }
            $n = $m[1] !== '' ? (int) $m[1] : 1;
            $desks = (int) $m[2];
            $seats = (int) $m[3];
            if ($n < 1 || $desks < 1 || $desks > self::MAX_ROW_DESKS || $seats < 1 || $seats > self::MAX_DESK_SEATS) {
                return false;
            }
            for ($i = 0; $i < $n; $i++) {
                $rows[] = [$desks, $seats];
            }
            if (count($rows) > self::MAX_LAYOUT_ROWS) {
                return false;
            }
        }
        return $rows ?: null;
    }

    /** [[7,2],[7,2],[8,2]] -> "7x2,7x2,8x2" (the stored form: one entry per row). */
    public static function formatLayout(array $rows): string
    {
        return implode(',', array_map(fn ($r) => (int) $r[0] . 'x' . (int) $r[1], $rows));
    }

    /** [[7,2],[7,2],[8,3]] -> "2x7x2, 8x3" (equal neighbouring rows grouped), for display and the Excel. */
    public static function compactLayout(array $rows): string
    {
        $parts = [];
        $n = count($rows);
        for ($i = 0; $i < $n;) {
            $j = $i;
            while ($j + 1 < $n && $rows[$j + 1] == $rows[$i]) {
                $j++;
            }
            $count = $j - $i + 1;
            $parts[] = ($count > 1 ? $count . 'x' : '') . $rows[$i][0] . 'x' . $rows[$i][1];
            $i = $j + 1;
        }
        return implode(', ', $parts);
    }

    /** Seats in the desk rows. */
    public static function layoutSeats(array $rows): int
    {
        return array_sum(array_map(fn ($r) => (int) $r[0] * (int) $r[1], $rows));
    }

    /**
     * Order the seats of one desk are used in when not all are: the two ends first, then each time the
     * seat farthest from the seats taken (5 seats: A, E, C, B, D), so students keep a gap where they can.
     */
    public static function seatOrder(int $seats): array
    {
        $order = [0];
        if ($seats > 1) {
            $order[] = $seats - 1;
        }
        while (count($order) < $seats) {
            $best = null;
            $bestDist = -1;
            for ($i = 0; $i < $seats; $i++) {
                if (in_array($i, $order, true)) {
                    continue;
                }
                $dist = min(array_map(fn ($o) => abs($o - $i), $order));
                if ($dist > $bestDist) {
                    $best = $i;
                    $bestDist = $dist;
                }
            }
            $order[] = $best;
        }
        return $order;
    }

    /**
     * Which seats to use when the room is to take only $cap students (fewer than its seats). The rows
     * stand side by side, so desk d of every row forms one line across the room, and the last seat
     * of a row's desk sits next to the first seat of the same desk in the row beside it. First one
     * seat on every desk; each further student goes where it makes the fewest pairs of students
     * sitting next to each other (then the desk with the fewest students, front row first). In each
     * line the seats are then placed to keep as many gaps as possible, ends of a desk preferred.
     * 24 in 6x2 + 6x3 + 6x2 (42 seats): every line is A_ | A_C | _B, so nobody sits next to anyone.
     *
     * @param list<array{0:int,1:int}> $rows
     * @return list<list<list<int>>> per row, per desk: the seat positions in use (sorted)
     */
    public static function seatMask(array $rows, int $cap): array
    {
        static $memo = [];
        $memoKey = self::formatLayout($rows) . '|' . $cap;
        if (isset($memo[$memoKey])) {
            return $memo[$memoKey];
        }
        $left = max(0, $cap);
        $count = [];
        foreach ($rows as $ri => [$desks]) {
            $count[$ri] = [];
            for ($d = 0; $d < $desks; $d++) {
                $count[$ri][$d] = $left > 0 ? 1 : 0;
                $left -= $count[$ri][$d];
            }
        }
        $maxDesks = $rows ? max(array_column($rows, 0)) : 0;
        $lineRows = [];     // desk depth => row indexes that have a desk there
        for ($d = 0; $d < $maxDesks; $d++) {
            foreach ($rows as $ri => [$desks]) {
                if ($d < $desks) {
                    $lineRows[$d][] = $ri;
                }
            }
        }
        $line = function (int $d) use ($rows, &$count, $lineRows): array {
            return self::lineBest(array_map(fn ($ri) => [$rows[$ri][1], $count[$ri][$d]], $lineRows[$d]));
        };
        $cost = [];
        for ($d = 0; $d < $maxDesks; $d++) {
            $cost[$d] = $line($d)[0];
        }
        while ($left > 0) {
            $best = null;
            $bestKey = null;
            for ($d = 0; $d < $maxDesks; $d++) {
                foreach ($lineRows[$d] as $ri) {
                    $n = $count[$ri][$d];
                    if ($n >= $rows[$ri][1]) {
                        continue;
                    }
                    $count[$ri][$d]++;
                    $c = $line($d)[0];
                    $count[$ri][$d]--;
                    $key = [$c - $cost[$d], $n, $ri, $d];
                    if ($bestKey === null || $key < $bestKey) {
                        $bestKey = $key;
                        $best = [$ri, $d, $c];
                    }
                }
            }
            if ($best === null) {
                break;
            }
            $count[$best[0]][$best[1]]++;
            $cost[$best[1]] = $best[2];
            $left--;
        }
        $mask = [];
        foreach ($rows as $ri => [$desks]) {
            $mask[$ri] = array_fill(0, $desks, []);
        }
        for ($d = 0; $d < $maxDesks; $d++) {
            foreach ($line($d)[1] as $i => $picks) {
                $mask[$lineRows[$d][$i]][$d] = $picks;
            }
        }
        return $memo[$memoKey] = $mask;
    }

    /**
     * Best seats for one line across the room: $desks = [[seats, students], ...] left to right.
     * Cost = 10000 per pair of neighbouring students (inside a desk or across two rows) plus each
     * seat's rank in seatOrder() (ends first). Returns [cost, [picked positions per desk]].
     */
    private static function lineBest(array $desks): array
    {
        $states = [0 => [0, []]];   // last seat of the previous desk used? => [cost, picks]
        foreach ($desks as [$seats, $n]) {
            $rank = array_flip(self::seatOrder($seats));
            $next = [];
            foreach ([0, 1] as $st) {
                if (!isset($states[$st])) {
                    continue;
                }
                foreach (self::combos($seats, $n) as $sub) {
                    $adj = ($st && $n > 0 && $sub[0] === 0) ? 1 : 0;
                    $pref = 0;
                    foreach ($sub as $i => $p) {
                        $pref += $rank[$p];
                        if ($i > 0 && $sub[$i - 1] === $p - 1) {
                            $adj++;
                        }
                    }
                    $c = $states[$st][0] + $adj * 10000 + $pref;
                    $ns = $n > 0 && $sub[$n - 1] === $seats - 1 ? 1 : 0;
                    if (!isset($next[$ns]) || $c < $next[$ns][0]) {
                        $next[$ns] = [$c, array_merge($states[$st][1], [$sub])];
                    }
                }
            }
            $states = $next;
        }
        $best = null;
        foreach ([0, 1] as $st) {
            if (isset($states[$st]) && ($best === null || $states[$st][0] < $best[0])) {
                $best = $states[$st];
            }
        }
        return $best ?? [0, []];
    }

    /** All ways to pick $k of the positions 0..$n-1, in order ([0,1], [0,2], [1,2], ...). */
    private static function combos(int $n, int $k, int $from = 0): array
    {
        if ($k === 0) {
            return [[]];
        }
        $out = [];
        for ($i = $from; $i <= $n - $k; $i++) {
            foreach (self::combos($n, $k - 1, $i + 1) as $rest) {
                $out[] = array_merge([$i], $rest);
            }
        }
        return $out;
    }

    /**
     * Seats picked by hand: rows separated by "|", desks by ",", one "1" (used) or "0" (empty) per
     * seat. Returns per row, per desk the positions in use, or false when it does not fit the rows.
     *
     * @param list<array{0:int,1:int}> $rows
     * @return list<list<list<int>>>|false
     */
    public static function parseSeatMask(string $text, array $rows): array|false
    {
        $parts = explode('|', trim($text));
        if (count($parts) !== count($rows)) {
            return false;
        }
        $mask = [];
        foreach ($rows as $ri => [$desks, $seats]) {
            $deskParts = explode(',', $parts[$ri]);
            if (count($deskParts) !== $desks) {
                return false;
            }
            foreach ($deskParts as $d => $bits) {
                $bits = trim($bits);
                if (strlen($bits) !== $seats || !preg_match('/^[01]+$/', $bits)) {
                    return false;
                }
                $mask[$ri][$d] = array_keys(array_filter(str_split($bits), fn ($b) => $b === '1'));
            }
        }
        return $mask;
    }

    /** The stored form of a seat mask (see parseSeatMask()). */
    public static function formatSeatMask(array $mask, array $rows): string
    {
        $out = [];
        foreach ($rows as $ri => [$desks, $seats]) {
            $ds = [];
            for ($d = 0; $d < $desks; $d++) {
                $on = array_flip($mask[$ri][$d] ?? []);
                $ds[] = implode('', array_map(fn ($s) => isset($on[$s]) ? '1' : '0', range(0, $seats - 1)));
            }
            $out[] = implode(',', $ds);
        }
        return implode('|', $out);
    }

    /** Seats in use in a seat mask. */
    public static function maskSeats(array $mask): int
    {
        return array_sum(array_map(fn ($row) => array_sum(array_map('count', $row)), $mask));
    }

    /**
     * The desk rows the allotment fills: the room's layout, or rows made up from the totals
     * (desks with the larger seat count first, so the capacity comes out exact).
     *
     * @return list<array{0:int,1:int}>
     */
    public static function seatRows(array $room): array
    {
        if (!empty($room['rows'])) {
            return $room['rows'];
        }
        $desks = (int) $room['desks'];
        $cap = (int) $room['capacity'];
        $base = $desks > 0 ? intdiv($cap, $desks) : 0;
        if ($base < 1) {
            return [[max(1, $cap), 1]];
        }
        $extra = $cap - $base * $desks;
        $rows = [];
        if ($extra > 0) {
            $rows[] = [$extra, $base + 1];
        }
        if ($desks - $extra > 0) {
            $rows[] = [$desks - $extra, $base];
        }
        return $rows;
    }

    public static function find(int $id): array
    {
        $stmt = Db::conn()->prepare('SELECT * FROM exam_rooms WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new HttpException(404, 'NOT_FOUND', 'Room not found');
        }
        return self::cast($row);
    }

    /**
     * Fill in what the form left out: capacity = desks x seats per desk, or seats per desk from
     * capacity / desks when that divides evenly. Throws when nothing gives a capacity.
     */
    public static function normalize(array $data, ?array $existing = null): array
    {
        if (array_key_exists('layout', $data)) {
            $rows = self::parseLayout($data['layout'] === null ? null : (string) $data['layout']);
            if ($rows === false) {
                throw new HttpException(422, 'VALIDATION', 'Validation failed', ['layout' => 'Rows must look like "7x2, 7x2, 8x3" (desks x seats per desk, one per row) or "2x7x2" (rows x desks x seats); up to '
                    . self::MAX_LAYOUT_ROWS . ' rows, ' . self::MAX_ROW_DESKS . ' desks a row, ' . self::MAX_DESK_SEATS . ' seats a desk']);
            }
            if ($rows === null) {
                $data['layout'] = null;
            } else {
                // The rows decide desks, seats per desk and capacity.
                $data['layout'] = self::formatLayout($rows);
                $data['desks'] = array_sum(array_column($rows, 0));
                // Capacity: the students to seat, at most the seats in the rows (blank = every seat).
                $seats = self::layoutSeats($rows);
                if (isset($data['capacity']) && (int) $data['capacity'] > $seats) {
                    throw new HttpException(422, 'VALIDATION', 'Validation failed', ['capacity' => "The rows have {$seats} seats: the room can take at most {$seats} students"]);
                }
                $data['capacity'] = isset($data['capacity']) ? (int) $data['capacity'] : $seats;
                $seatKinds = array_unique(array_column($rows, 1));
                $data['seats_per_desk'] = count($seatKinds) === 1 ? (int) reset($seatKinds) : null;
                if ($data['desks'] > 1000) {
                    throw new HttpException(422, 'VALIDATION', 'Validation failed', ['layout' => 'At most 1000 desks in a room']);
                }
            }
        }
        if (array_key_exists('seat_mask', $data)) {
            $text = trim((string) ($data['seat_mask'] ?? ''));
            if ($text === '') {
                $data['seat_mask'] = null;
            } else {
                $rowsFor = array_key_exists('layout', $data) ? ($data['layout'] !== null ? self::parseLayout($data['layout']) : null) : ($existing['rows'] ?? null);
                if (!$rowsFor) {
                    throw new HttpException(422, 'VALIDATION', 'Validation failed', ['seat_mask' => 'Seats can be picked only in a room with desk rows']);
                }
                $mask = self::parseSeatMask($text, $rowsFor);
                if ($mask === false) {
                    throw new HttpException(422, 'VALIDATION', 'Validation failed', ['seat_mask' => 'The seats picked do not match the rows: pick them again']);
                }
                $used = self::maskSeats($mask);
                if ($used < 1) {
                    throw new HttpException(422, 'VALIDATION', 'Validation failed', ['seat_mask' => 'Pick at least one seat to use']);
                }
                $data['seat_mask'] = self::formatSeatMask($mask, $rowsFor);
                $data['capacity'] = $used;
            }
        } elseif (array_key_exists('layout', $data)) {
            // New rows: seats picked for the old rows no longer fit.
            $data['seat_mask'] = null;
        }
        $merged = $data + ($existing ?? []);
        foreach (['centre', 'name'] as $f) {
            if (array_key_exists($f, $data)) {
                $data[$f] = trim((string) preg_replace('/\s+/u', ' ', (string) $data[$f]));
            }
        }
        if (array_key_exists('floor', $data)) {
            $floor = trim((string) preg_replace('/\s+/u', ' ', (string) $data['floor']));
            $data['floor'] = $floor !== '' ? $floor : null;
        }
        if (array_key_exists('notes', $data)) {
            $notes = trim((string) $data['notes']);
            $data['notes'] = $notes !== '' ? $notes : null;
        }
        $desks = $merged['desks'] ?? null;
        $per = $merged['seats_per_desk'] ?? null;
        $deskChange = array_key_exists('desks', $data) || array_key_exists('seats_per_desk', $data);
        if (!empty($data['layout'])) {
            // Worked out from the rows above.
        } elseif (!isset($data['capacity'])) {
            // Capacity left blank: desks x seats per desk (only recomputed when desks or seats change).
            if ($desks !== null && $per !== null && ($deskChange || $existing === null)) {
                $data['capacity'] = (int) $desks * (int) $per;
            }
        } elseif (!array_key_exists('seats_per_desk', $data) && $desks) {
            // Capacity given without seats per desk: derive it when it divides evenly (else mixed desks).
            $data['seats_per_desk'] = $data['capacity'] % $desks === 0 ? intdiv($data['capacity'], (int) $desks) : null;
        }
        $finalCap = $data['capacity'] ?? ($existing['capacity'] ?? null);
        if ($finalCap === null) {
            throw new HttpException(422, 'VALIDATION', 'Validation failed', ['capacity' => 'Give the seating capacity, or desks and seats per desk']);
        }
        if ($finalCap > 1000) {
            throw new HttpException(422, 'VALIDATION', 'Validation failed', ['capacity' => 'Seating capacity must be at most 1000']);
        }
        return $data;
    }

    public static function create(array $data): int
    {
        $data = self::normalize($data);
        foreach (['centre' => 'Centre', 'name' => 'Room / Class', 'desks' => 'Desks (or the rows)'] as $f => $label) {
            if (!isset($data[$f]) || $data[$f] === '') {
                throw new HttpException(422, 'VALIDATION', 'Validation failed', [$f === 'desks' && array_key_exists('layout', $data) ? 'layout' : $f => "{$label} is required"]);
            }
        }
        self::assertUnique($data['centre'], $data['name'], null);
        $data += ['floor' => null, 'seats_per_desk' => null, 'notes' => null, 'is_active' => 1, 'sort_order' => self::nextSortOrder(), 'layout' => null, 'seat_mask' => null];
        $cols = ['centre', 'floor', 'name', 'desks', 'seats_per_desk', 'capacity', 'layout', 'seat_mask', 'notes', 'is_active', 'sort_order'];
        $row = array_intersect_key($data, array_flip($cols));
        Db::conn()->prepare('INSERT INTO exam_rooms (' . implode(', ', array_keys($row)) . ') VALUES (:' . implode(', :', array_keys($row)) . ')')->execute($row);
        return (int) Db::conn()->lastInsertId();
    }

    public static function update(int $id, array $data): void
    {
        $existing = self::find($id);
        if (!$data) {
            throw new HttpException(400, 'BAD_REQUEST', 'No fields to update');
        }
        $data = self::normalize($data, $existing);
        foreach (['centre' => 'Centre', 'name' => 'Room / Class'] as $f => $label) {
            if (array_key_exists($f, $data) && $data[$f] === '') {
                throw new HttpException(422, 'VALIDATION', 'Validation failed', [$f => "{$label} is required"]);
            }
        }
        if (isset($data['centre']) || isset($data['name'])) {
            self::assertUnique($data['centre'] ?? $existing['centre'], $data['name'] ?? $existing['name'], $id);
        }
        $sets = implode(', ', array_map(fn ($f) => "{$f} = :{$f}", array_keys($data)));
        Db::conn()->prepare("UPDATE exam_rooms SET {$sets} WHERE id = :id")->execute($data + ['id' => $id]);
    }

    public static function delete(int $id): void
    {
        self::find($id);
        Db::conn()->prepare('DELETE FROM exam_rooms WHERE id = :id')->execute(['id' => $id]);
    }

    private static function assertUnique(string $centre, string $name, ?int $exceptId): void
    {
        $stmt = Db::conn()->prepare('SELECT id FROM exam_rooms WHERE centre = :c AND name = :n AND id <> :id');
        $stmt->execute(['c' => $centre, 'n' => $name, 'id' => $exceptId ?? 0]);
        if ($stmt->fetch()) {
            throw new HttpException(422, 'VALIDATION', 'Validation failed', ['name' => 'This room is already listed for this centre']);
        }
    }

    private static function nextSortOrder(): int
    {
        return (int) Db::conn()->query('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM exam_rooms')->fetchColumn();
    }

    // ---- Excel ---------------------------------------------------------------------------

    public static function template(): Spreadsheet
    {
        $wb = new Spreadsheet();
        $sheet = $wb->getActiveSheet();
        $sheet->setTitle('Rooms');
        $widths = [26, 30, 22, 22, 9, 14, 16, 30];
        foreach (self::TEMPLATE_HEADERS as $i => $h) {
            $sheet->setCellValue([$i + 1, 1], $h);
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($widths[$i]);
        }
        $sheet->getStyle('A1:H1')->getFont()->setBold(true);
        $sheet->getStyle('A1:H1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFDCE5F5');
        $rows = self::all();
        if (!$rows) {
            $rows = [
                ['centre' => 'DDE', 'floor' => 'B Floor', 'name' => 'B2', 'layout' => '7x2,7x2,8x2,8x2', 'desks' => 30, 'seats_per_desk' => 2, 'capacity' => 60, 'notes' => 'Example rows: 4 rows of 7, 7, 8, 8 desks, 2 per desk'],
                ['centre' => 'DDE', 'floor' => 'B Floor', 'name' => 'Room No. 02', 'layout' => null, 'desks' => 32, 'seats_per_desk' => 2, 'capacity' => 64, 'notes' => 'Example totals only: replace it'],
                ['centre' => 'Aryabhatta', 'floor' => 'Ground Floor', 'name' => 'Computer Lab', 'layout' => null, 'desks' => 60, 'seats_per_desk' => 1, 'capacity' => 60, 'notes' => null],
            ];
        }
        foreach ($rows as $i => $r) {
            $sheet->fromArray([$r['centre'], $r['floor'], $r['name'], $r['layout'] !== null ? self::compactLayout(self::parseLayout($r['layout']) ?: []) : null,
                $r['desks'], $r['seats_per_desk'], $r['capacity'], $r['notes']], null, 'A' . ($i + 2));
        }
        $sheet->freezePane('A2');
        $notes = $wb->createSheet();
        $notes->setTitle('Notes');
        foreach ([
            'One row per room / class. Centre and Room / Class are required, and either Rows Layout or Desks.',
            'Rows Layout (optional): the desk rows of the room, front to back. "7x2, 7x2, 8x2, 8x2" = 4 rows of 7, 7, 8 and 8 desks with 2 seats each; "2x7x2, 2x8x3" = 2 rows of 7 desks x 2 seats and 2 rows of 8 desks x 3 seats. When given, Desks and Seats per Desk are worked out from it, and Seating Capacity may be left blank (every seat) or set lower to seat fewer students (e.g. 24 in a room of 42 seats: one per desk first, then seats that keep an empty seat beside each student, such as the far end of a 3-seat desk, then the rest from the front row).',
            'Seating Capacity = Desks x Seats per Desk when left blank. For a room with mixed desks (e.g. 12 desks of 2 and 6 desks of 3) give the total desks (18) and the total capacity (42) and leave Seats per Desk blank.',
            'Students of one paper never get more than one seat per desk, so Desks is also the most students of one paper the room takes.',
            'Rows are matched on Centre + Room / Class: an existing room is updated, a new one is added. Rooms not in the file are left as they are.',
            'The old "Seating Capacity" sheet can be uploaded as it is (Building, Floor, Room / Qtr, Desk Capacity "32 * 2 = 64", Seating Capacity).',
        ] as $i => $line) {
            $notes->setCellValue('A' . ($i + 1), $line);
        }
        $notes->getColumnDimension('A')->setWidth(140);
        $wb->setActiveSheetIndex(0);
        return $wb;
    }

    /**
     * Import rooms from the template, or from the old "Seating Capacity" sheet: the header row is found
     * by name, Building / Floor carry down when blank, "Desk Capacity" like "32 * 2 = 64" gives desks and
     * seats per desk, and a row with no room name but a desk capacity adds those desks to the room above
     * (mixed desks). Rows that cannot be used are skipped with a note; bad numbers block the upload.
     *
     * @return array{valid:int, inserted:int, updated:int, skipped:int, warnings:list<array{row:int,message:string}>}
     */
    public static function import(array $file, bool $dryRun): array
    {
        if (empty($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpException(422, 'UPLOAD_INVALID', 'No file uploaded', ['rows' => []]);
        }
        if ($file['size'] > self::MAX_SIZE) {
            throw new HttpException(422, 'UPLOAD_INVALID', 'File exceeds the 5 MB limit', ['rows' => []]);
        }
        $ext = strtolower((string) pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($ext !== 'xlsx' || file_get_contents($file['tmp_name'], false, null, 0, 2) !== 'PK') {
            throw new HttpException(422, 'UPLOAD_INVALID', 'Upload the rooms as an .xlsx file', ['rows' => []]);
        }
        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $sheet = $reader->load($file['tmp_name'])->getSheet(0);
        } catch (\Throwable) {
            throw new HttpException(422, 'UPLOAD_INVALID', 'Could not read the uploaded file', ['rows' => []]);
        }
        $highest = min($sheet->getHighestDataRow(), self::MAX_ROWS + 10);
        $lastCol = min(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 30);
        $cell = static fn (int $c, int $r): string => trim((string) preg_replace('/\s+/u', ' ', (string) $sheet->getCell([$c, $r])->getValue()));

        // Find the header row (first 15 rows) and map columns by name.
        $map = null;
        $headerRow = 0;
        for ($r = 1; $r <= min(15, $highest) && $map === null; $r++) {
            $cols = [];
            for ($c = 1; $c <= $lastCol; $c++) {
                $h = mb_strtolower($cell($c, $r));
                if ($h === '') {
                    continue;
                }
                $key = match (true) {
                    (bool) preg_match('/layout|^rows?$|desk\s*rows/', $h) => 'layout',
                    (bool) preg_match('/seats?\s*per\s*desk/', $h) => 'per',
                    (bool) preg_match('/desk\s*capacity/', $h) => 'deskcap',
                    (bool) preg_match('/^(no\.?\s*of\s*)?desks?$/', $h) => 'desks',
                    (bool) preg_match('/capacity/', $h) => 'capacity',
                    (bool) preg_match('/centre|center|building/', $h) => 'centre',
                    (bool) preg_match('/floor/', $h) => 'floor',
                    (bool) preg_match('/room|class|qtr/', $h) => 'name',
                    (bool) preg_match('/note|remark/', $h) => 'notes',
                    default => null,
                };
                if ($key !== null && !isset($cols[$key])) {
                    $cols[$key] = $c;
                }
            }
            if (isset($cols['name']) && (isset($cols['capacity']) || isset($cols['deskcap']) || isset($cols['desks']))) {
                $map = $cols;
                $headerRow = $r;
            }
        }
        if ($map === null) {
            throw new HttpException(422, 'UPLOAD_INVALID', 'Header row not found', ['rows' => [['row' => 1, 'field' => 'header',
                'message' => 'Expected columns: ' . implode(', ', self::TEMPLATE_HEADERS) . ' (or the old Building / Floor / Room / Desk Capacity / Seating Capacity sheet)']]]);
        }
        $oldFormat = isset($map['deskcap']);

        $errors = [];
        $warnings = [];
        $rooms = [];      // "centre|name" (lower) => room
        $order = [];
        $centre = '';
        $floor = '';
        $last = null;     // key of the room above (for continuation rows)
        for ($r = $headerRow + 1; $r <= $highest; $r++) {
            $get = static fn (string $k): string => isset($map[$k]) ? $cell($map[$k], $r) : '';
            $rowCentre = $get('centre');
            $rowFloor = $get('floor');
            $name = $get('name');
            $deskCap = $get('deskcap');
            $desksRaw = $get('desks');
            $perRaw = $get('per');
            $capRaw = $get('capacity');
            $layoutRaw = $get('layout');
            if ($rowCentre === '' && $rowFloor === '' && $name === '' && $deskCap === '' && $desksRaw === '' && $capRaw === '' && $layoutRaw === '') {
                continue;
            }
            if ($oldFormat) {      // blank Building / Floor = same as the row above
                if ($rowCentre !== '') {
                    $centre = $rowCentre;
                    $floor = $rowFloor;
                } elseif ($rowFloor !== '') {
                    $floor = $rowFloor;
                }
            } else {
                $centre = $rowCentre;
                $floor = $rowFloor;
            }

            $desks = null;
            $per = null;
            $cap = null;
            if ($deskCap !== '' && preg_match_all('/(\d+)\s*[*x×]\s*(\d+)/u', $deskCap, $m, PREG_SET_ORDER)) {
                $desks = 0;
                $cap = 0;
                $pers = [];
                foreach ($m as $p) {
                    $desks += (int) $p[1];
                    $cap += (int) $p[1] * (int) $p[2];
                    $pers[(int) $p[2]] = true;
                }
                $per = count($pers) === 1 ? array_key_first($pers) : null;
            }
            if ($desksRaw !== '') {
                if (!ctype_digit($desksRaw)) {
                    $errors[] = ['row' => $r, 'field' => 'desks', 'message' => 'Desks must be a whole number'];
                    continue;
                }
                $desks = (int) $desksRaw;
            }
            if ($perRaw !== '') {
                if (!ctype_digit($perRaw) || (int) $perRaw < 1 || (int) $perRaw > 10) {
                    $errors[] = ['row' => $r, 'field' => 'seats_per_desk', 'message' => 'Seats per Desk must be a whole number from 1 to 10'];
                    continue;
                }
                $per = (int) $perRaw;
            }
            if ($cap === null && $capRaw !== '') {
                if (!ctype_digit($capRaw)) {
                    $errors[] = ['row' => $r, 'field' => 'capacity', 'message' => 'Seating Capacity must be a whole number'];
                    continue;
                }
                $cap = (int) $capRaw;
            }
            if ($cap === null && $desks !== null && $per !== null) {
                $cap = $desks * $per;
            }
            $layout = null;
            if ($layoutRaw !== '') {
                $rowsL = self::parseLayout($layoutRaw);
                if ($rowsL === false || $rowsL === null) {
                    $errors[] = ['row' => $r, 'field' => 'layout', 'message' => 'Rows Layout must look like "7x2, 7x2, 8x3" or "2x7x2, 2x8x3"'];
                    continue;
                }
                $layout = self::formatLayout($rowsL);
                $desks = array_sum(array_column($rowsL, 0));
                $seatsL = self::layoutSeats($rowsL);
                // A Seating Capacity below the seats of the rows = the students the room is to take.
                $cap = $capRaw !== '' && ctype_digit($capRaw) && (int) $capRaw >= 1 ? (int) $capRaw : $seatsL;
                if ($cap > $seatsL) {
                    $errors[] = ['row' => $r, 'field' => 'capacity', 'message' => "Seating Capacity {$cap} is more than the {$seatsL} seats of the Rows Layout"];
                    continue;
                }
                $kinds = array_unique(array_column($rowsL, 1));
                $per = count($kinds) === 1 ? (int) reset($kinds) : null;
            }

            if ($name === '') {
                // Old sheet: extra desks of the room above ("6 * 3 = 18" under "12 * 2 = 24").
                if ($oldFormat && $last !== null && $desks !== null && $cap !== null) {
                    $rooms[$last]['desks'] += $desks;
                    $rooms[$last]['capacity'] += $cap;
                    if ($rooms[$last]['seats_per_desk'] !== $per) {
                        $rooms[$last]['seats_per_desk'] = null;
                    }
                    continue;
                }
                $warnings[] = ['row' => $r, 'message' => 'No room name: row skipped'];
                continue;
            }
            if ($centre === '') {
                $errors[] = ['row' => $r, 'field' => 'centre', 'message' => 'Centre is required'];
                continue;
            }
            if (mb_strlen($centre) > 60 || mb_strlen($name) > 60 || mb_strlen($floor) > 80) {
                $errors[] = ['row' => $r, 'field' => 'name', 'message' => 'Centre and Room / Class may have 60 characters, Floor 80'];
                continue;
            }
            if ($cap === null || $cap < 1) {
                $warnings[] = ['row' => $r, 'message' => "\"{$name}\" ({$centre}) has no seating capacity: row skipped"];
                $last = null;
                continue;
            }
            $desks ??= $per ? intdiv($cap, $per) : $cap;
            if ($desks < 1 || $cap > 1000 || $desks > 1000) {
                $errors[] = ['row' => $r, 'field' => 'capacity', 'message' => 'Desks and Seating Capacity must be from 1 to 1000'];
                continue;
            }
            $key = mb_strtolower($centre . '|' . $name);
            if (isset($rooms[$key]) && $rooms[$key]['floor'] !== ($floor !== '' ? $floor : null) && $floor !== '') {
                // Same room name in the same building but on another floor / department (old sheets have
                // "Room No. 01" under several departments): a different room, named after its floor.
                $tag = preg_match('/department\s+of\s+(.+)$/iu', $floor, $dm) ? trim($dm[1]) : $floor;
                $renamed = mb_substr($name . ' (' . $tag . ')', 0, 60);
                $warnings[] = ['row' => $r, 'message' => "\"{$name}\" ({$centre}) is also on row {$rooms[$key]['row']}: added as \"{$renamed}\" (rename it in the list if you like)"];
                $name = $renamed;
                $key = mb_strtolower($centre . '|' . $name);
            }
            if (isset($rooms[$key])) {
                $warnings[] = ['row' => $r, 'message' => "\"{$name}\" ({$centre}) is listed again (row {$rooms[$key]['row']} kept): row skipped"];
                $last = null;
                continue;
            }
            $rooms[$key] = ['row' => $r, 'centre' => $centre, 'floor' => $floor !== '' ? $floor : null, 'name' => $name,
                'desks' => $desks, 'seats_per_desk' => $per, 'capacity' => $cap, 'layout' => $layout, 'notes' => ($n = $get('notes')) !== '' ? mb_substr($n, 0, 200) : null];
            $order[] = $key;
            $last = $key;
        }
        if ($errors) {
            throw new HttpException(422, 'UPLOAD_INVALID', count($errors) . ' row(s) failed validation', ['rows' => $errors]);
        }
        foreach ($rooms as $k => $room) {
            if ($room['capacity'] > 1000) {
                $errors[] = ['row' => $room['row'], 'field' => 'capacity', 'message' => 'Seating Capacity must be at most 1000'];
            }
        }
        if ($errors) {
            throw new HttpException(422, 'UPLOAD_INVALID', count($errors) . ' row(s) failed validation', ['rows' => $errors]);
        }
        if (!$rooms) {
            throw new HttpException(422, 'UPLOAD_INVALID', 'No rooms found in the file', ['rows' => array_map(fn ($w) => $w + ['field' => 'row'], $warnings)]);
        }

        $pdo = Db::conn();
        $existing = [];
        foreach ($pdo->query('SELECT * FROM exam_rooms')->fetchAll() as $e) {
            $existing[mb_strtolower($e['centre'] . '|' . $e['name'])] = $e;
        }
        $inserted = 0;
        $updated = 0;
        $same = 0;
        $run = function (PDO $pdo) use ($rooms, $order, $existing, $dryRun, &$inserted, &$updated, &$same): void {
            $sort = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM exam_rooms')->fetchColumn();
            $ins = $pdo->prepare('INSERT INTO exam_rooms (centre, floor, name, desks, seats_per_desk, capacity, layout, notes, sort_order)
                VALUES (:centre, :floor, :name, :desks, :per, :capacity, :layout, :notes, :sort)');
            // A file without a layout for a room keeps the layout already saved (when the totals still match).
            $upd = $pdo->prepare('UPDATE exam_rooms SET floor = :floor, desks = :desks, seats_per_desk = :per, capacity = :capacity, layout = :layout, seat_mask = :mask, notes = COALESCE(:notes, notes) WHERE id = :id');
            foreach ($order as $k) {
                $room = $rooms[$k];
                $vals = ['floor' => $room['floor'], 'desks' => $room['desks'], 'per' => $room['seats_per_desk'], 'capacity' => $room['capacity'], 'layout' => $room['layout'], 'notes' => $room['notes']];
                if (isset($existing[$k])) {
                    $e = $existing[$k];
                    $eLayout = isset($e['layout']) && $e['layout'] !== '' ? $e['layout'] : null;
                    if ($vals['layout'] === null && $eLayout !== null && (int) $e['desks'] === $room['desks'] && (int) $e['capacity'] === $room['capacity']) {
                        $vals['layout'] = $eLayout;
                        $vals['per'] = $e['seats_per_desk'] !== null ? (int) $e['seats_per_desk'] : null;
                        $room['seats_per_desk'] = $vals['per'];
                    }
                    // Seats picked by hand stay while the rows stay the same (they set the capacity).
                    $eMask = isset($e['seat_mask']) && $e['seat_mask'] !== '' ? $e['seat_mask'] : null;
                    $vals['mask'] = $eMask !== null && $vals['layout'] === $eLayout ? $eMask : null;
                    if ($vals['mask'] !== null) {
                        $vals['capacity'] = (int) $e['capacity'];
                        $room['capacity'] = $vals['capacity'];
                    }
                    $changed = $e['floor'] !== $room['floor'] || (int) $e['desks'] !== $room['desks'] || (int) $e['capacity'] !== $room['capacity']
                        || ($e['seats_per_desk'] !== null ? (int) $e['seats_per_desk'] : null) !== $room['seats_per_desk']
                        || ($room['notes'] !== null && $room['notes'] !== $e['notes'])
                        || $vals['layout'] !== $eLayout || $vals['mask'] !== $eMask;
                    if (!$changed) {
                        $same++;
                        continue;
                    }
                    $updated++;
                    if (!$dryRun) {
                        $upd->execute($vals + ['id' => $e['id']]);
                    }
                } else {
                    $inserted++;
                    $sort += 10;
                    unset($vals['mask']);
                    if (!$dryRun) {
                        $ins->execute($vals + ['centre' => $room['centre'], 'name' => $room['name'], 'sort' => $sort]);
                    }
                }
            }
        };
        $dryRun ? $run($pdo) : Db::transaction($run);
        return ['valid' => $inserted, 'inserted' => $inserted, 'updated' => $updated, 'skipped' => $same, 'warnings' => $warnings];
    }

    // ---- Rooms of an exam cycle ------------------------------------------------------------

    /** Active rooms with a `selected` flag for the cycle, plus inactive rooms that are still selected. */
    public static function cycleRooms(int $cycleId): array
    {
        DutyService::cycle($cycleId);
        $stmt = Db::conn()->prepare('SELECT room_id FROM exam_cycle_rooms WHERE exam_cycle_id = :c');
        $stmt->execute(['c' => $cycleId]);
        $selected = array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        $out = [];
        foreach (self::all() as $r) {
            $r['selected'] = isset($selected[$r['id']]);
            if ($r['is_active'] || $r['selected']) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /** @param list<int> $roomIds */
    public static function setCycleRooms(int $cycleId, array $roomIds): int
    {
        DutyService::cycle($cycleId);
        $ids = array_values(array_unique(array_map('intval', $roomIds)));
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = Db::conn()->prepare("SELECT COUNT(*) FROM exam_rooms WHERE id IN ({$in})");
            $stmt->execute($ids);
            if ((int) $stmt->fetchColumn() !== count($ids)) {
                throw new HttpException(422, 'VALIDATION', 'Unknown room in the selection');
            }
        }
        Db::transaction(function (PDO $pdo) use ($cycleId, $ids): void {
            $pdo->prepare('DELETE FROM exam_cycle_rooms WHERE exam_cycle_id = :c')->execute(['c' => $cycleId]);
            $ins = $pdo->prepare('INSERT INTO exam_cycle_rooms (exam_cycle_id, room_id) VALUES (:c, :r)');
            foreach ($ids as $id) {
                $ins->execute(['c' => $cycleId, 'r' => $id]);
            }
        });
        return count($ids);
    }

    // ---- Automatic allotment ---------------------------------------------------------------

    /**
     * Seat every regular session of the cycle in the cycle's chosen rooms.
     * $mode 'all' replaces the seating of every session; 'empty' only fills sessions with no seating yet.
     * With $dryRun the plan is returned without saving.
     *
     * @return array{sessions:list<array>, allotted:int, kept:int, rooms:int, seated:int, unseated:int, saved:bool}
     */
    public static function allot(int $cycleId, string $mode, bool $dryRun): array
    {
        $pdo = Db::conn();
        $roster = DutyService::roster($cycleId, $pdo);
        if ($roster['status'] === 'PUBLISHED') {
            throw new HttpException(409, 'ROSTER_PUBLISHED', 'This duty roster is published. Unpublish it before changing the seating.');
        }
        $rooms = array_values(array_filter(self::cycleRooms($cycleId), fn ($r) => $r['selected']));
        if (!$rooms) {
            throw new HttpException(422, 'NO_ROOMS', 'Choose the rooms for this exam cycle first');
        }
        // Two rooms printed with the same name would clash in the seating (it is keyed by room name).
        $labels = [];
        foreach ($rooms as $r) {
            $labels[mb_strtolower($r['label'])][] = $r['label'] . ($r['floor'] ? ' (' . $r['floor'] . ')' : '');
        }
        $clash = array_filter($labels, fn ($l) => count($l) > 1);
        if ($clash) {
            throw new HttpException(422, 'ROOM_NAME_CLASH', 'These rooms have the same name in the seating: '
                . implode('; ', array_map(fn ($l) => implode(' / ', $l), $clash)) . '. Rename one of them in Admin > Rooms & Capacity.');
        }
        $slots = DutyService::examSlots($cycleId, $pdo);
        if (!$slots) {
            throw new HttpException(422, 'NO_EXAMS', 'This exam cycle has no scheduled exams yet');
        }
        $hasSeating = [];
        $stmt = $pdo->prepare('SELECT DISTINCT exam_date, time_slot_id FROM duty_rooms WHERE roster_id = :r');
        $stmt->execute(['r' => $roster['id']]);
        foreach ($stmt->fetchAll() as $s) {
            $hasSeating[$s['exam_date'] . '|' . (int) $s['time_slot_id']] = true;
        }

        $stmt = $pdo->prepare(
            "SELECT e.exam_date, e.time_slot_id, e.course_code, e.semester, e.student_count, p.name AS program
             FROM exam_entries e JOIN programs p ON p.id = e.program_id
             WHERE e.exam_cycle_id = :c AND e.exam_type = 'REGULAR'
             ORDER BY e.exam_date, e.time_slot_id, p.name, e.semester, e.course_code"
        );
        $stmt->execute(['c' => $cycleId]);
        $entries = [];
        foreach ($stmt->fetchAll() as $e) {
            $entries[$e['exam_date'] . '|' . (int) $e['time_slot_id']][] = $e;
        }

        $seating = [];
        $sessions = [];
        $kept = 0;
        $totalRooms = 0;
        $seatedAll = 0;
        $unseatedAll = 0;
        foreach ($slots as $k => $slot) {
            $key = $slot['exam_date'] . '|' . $slot['time_slot_id'];
            if ($mode === 'empty' && isset($hasSeating[$key])) {
                $kept++;
                continue;
            }
            $plan = self::planSession($entries[$key] ?? [], $rooms);
            $seating[] = ['exam_date' => $slot['exam_date'], 'time_slot_id' => $slot['time_slot_id'], 'rooms' => $plan['rooms']];
            $seated = array_sum(array_column($plan['rooms'], 1));
            $unseated = array_sum(array_column($plan['unseated'], 'students'));
            $sessions[] = [
                'exam_date' => $slot['exam_date'], 'time_slot_label' => $slot['time_slot_label'],
                'registered' => $slot['total_students'], 'seated' => $seated, 'unseated' => $unseated,
                'rooms' => count($plan['rooms']), 'capacity' => array_sum(array_column($rooms, 'capacity')),
                'unseated_groups' => $plan['unseated'],
            ];
            $totalRooms += count($plan['rooms']);
            $seatedAll += $seated;
            $unseatedAll += $unseated;
        }
        if (!$dryRun && $seating) {
            DutyService::replaceSeating($cycleId, $seating);
        }
        return ['sessions' => $sessions, 'allotted' => count($seating), 'kept' => $kept, 'rooms' => $totalRooms,
            'seated' => $seatedAll, 'unseated' => $unseatedAll, 'saved' => !$dryRun && (bool) $seating];
    }

    /**
     * Seat one session, desk by desk. Each date-sheet entry (programme + semester + paper) is a group.
     * Rooms are filled in order; in a room the desk rows are filled front to back, row after row, and
     * every seat position of a desk (seat A, seat B, ...) keeps its group running down the column, as
     * in the Exam Branch's plans. A desk never gets two students of the same paper, unless
     * a seat kept empty (seatMask() or picked by hand) lies between them. When a seat's group
     * runs out (or would repeat a paper on the desk), the group already started goes first, then the
     * largest group left.
     *
     * Each room comes back as the seating spec DutyService::replaceSeating() takes, plus the seat map
     * at index 6: ['groups' => [{program, semester, code}], 'rows' => [{desks, seats, cols: [[group
     * index per desk, or null], one list per seat]}]].
     *
     * @param list<array> $entries exam_entries rows of the session
     * @param list<array> $rooms   chosen rooms, in fill order
     * @return array{rooms:list<array>, unseated:list<array{program:string,semester:int,course_code:string,students:int}>}
     */
    public static function planSession(array $entries, array $rooms): array
    {
        $groups = [];
        foreach ($entries as $i => $e) {
            $code = strtoupper(trim((string) $e['course_code']));
            $groups[] = ['program' => trim((string) $e['program']), 'semester' => (int) $e['semester'], 'code' => $code,
                'paper' => $code !== '' ? $code : '#' . $i, 'left' => (int) $e['student_count'], 'started' => false];
        }
        // Largest groups first; ties keep the date-sheet order.
        $idx = array_keys($groups);
        usort($idx, fn ($a, $b) => [$groups[$b]['left'], $a] <=> [$groups[$a]['left'], $b]);

        $pick = static function (array $used, array $current, int $seat) use (&$groups, $idx): ?int {
            $elsewhere = array_flip(array_filter($current, fn ($g, $s) => $g !== null && $s !== $seat, ARRAY_FILTER_USE_BOTH));
            // 1. a group already started, 2. the largest new group; both kept out of other seat columns
            // (a group in two columns would keep meeting itself on a desk). 3. anything that fits.
            foreach ([[true, true], [false, true], [null, false]] as [$wantStarted, $avoidElsewhere]) {
                foreach ($idx as $i) {
                    $g = $groups[$i];
                    if ($g['left'] <= 0 || isset($used[$g['paper']])) {
                        continue;
                    }
                    if ($wantStarted !== null && $g['started'] !== $wantStarted) {
                        continue;
                    }
                    if ($avoidElsewhere && isset($elsewhere[$i])) {
                        continue;
                    }
                    return $i;
                }
            }
            return null;
        };

        $out = [];
        foreach ($rooms as $room) {
            if (!array_filter($groups, fn ($g) => $g['left'] > 0)) {
                break;
            }
            $current = [];   // seat position => group index running down that column
            $placed = [];    // group index => students in this room
            $map = [];       // group index => index in this room's seat map
            $rowsOut = [];
            $roomRows = self::seatRows($room);
            // A room to take fewer students than its seats uses only some seats of each desk.
            $mask = self::roomMask($room);
            foreach ($roomRows as $ri => [$desks, $seats]) {
                $cols = array_fill(0, $seats, array_fill(0, $desks, null));
                for ($d = 0; $d < $desks; $d++) {
                    $used = [];
                    $prev = null;
                    foreach ($mask !== null ? $mask[$ri][$d] : range(0, $seats - 1) as $s) {
                        if ($prev !== null && $s > $prev + 1) {
                            $used = [];   // an empty seat in between: the same paper may sit here again
                        }
                        $prev = $s;
                        $g = $current[$s] ?? null;
                        if ($g === null || $groups[$g]['left'] <= 0 || isset($used[$groups[$g]['paper']])) {
                            $g = $pick($used, $current, $s);
                            $current[$s] = $g;
                        }
                        if ($g === null) {
                            continue;
                        }
                        $groups[$g]['left']--;
                        $groups[$g]['started'] = $groups[$g]['left'] > 0;
                        $used[$groups[$g]['paper']] = true;
                        $placed[$g] = ($placed[$g] ?? 0) + 1;
                        $map[$g] ??= count($map);
                        $cols[$s][$d] = $map[$g];
                    }
                }
                $rowsOut[] = ['desks' => $desks, 'seats' => $seats, 'cols' => $cols];
            }
            if (!$placed) {
                continue;
            }
            $programs = [];
            $codes = [];
            $seatGroups = [];
            foreach ($map as $g => $m) {
                $grp = $groups[$g];
                $seatGroups[$m] = ['program' => $grp['program'], 'semester' => $grp['semester'], 'code' => $grp['code']];
                $pk = DutyService::programKey($grp['program'], $grp['semester']);
                $programs[$pk] ??= ['program' => $grp['program'], 'semester' => $grp['semester'], 'students' => 0];
                $programs[$pk]['students'] += $placed[$g];
                // Only codes the seating can store as they are (combined "A / B" codes are left out).
                if ($grp['code'] !== '' && DutyService::splitCodes($grp['code']) === [$grp['code']]) {
                    $codes[$grp['code']] = true;
                }
            }
            ksort($seatGroups);
            $out[] = [$room['label'], array_sum($placed), implode(', ', array_keys($codes)), $room['centre'], array_values($programs),
                (string) ($room['floor'] ?? ''), ['groups' => array_values($seatGroups), 'rows' => $rowsOut]];
        }
        $unseated = [];
        foreach ($groups as $g) {
            if ($g['left'] > 0) {
                $unseated[] = ['program' => $g['program'], 'semester' => $g['semester'], 'course_code' => $g['code'], 'students' => $g['left']];
            }
        }
        return ['rooms' => $out, 'unseated' => $unseated];
    }
}

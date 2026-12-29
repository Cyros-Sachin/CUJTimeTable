<?php
/** @var array $cycle */
/** @var array $page   one SeatPlanService::notices() entry */
/** @var string|null $note */

// Seating notice for the door of a room (A4 landscape, one page): title, the room and its classes, ROW
// blocks with one column per seat and the roll number on every seat, and the room name in large letters.
use App\Services\DutyAttendanceService;
use App\Services\SeatPlanService;

$ordinal = static fn (int $n): string => $n . (in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th'));
$roman = static function (int $n): string {
    $out = '';
    foreach (['L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1] as $r => $v) {
        while ($n >= $v) {
            $out .= $r;
            $n -= $v;
        }
    }
    return $out;
};
$sessions = $page['sessions'];
$shifts = array_values(array_unique(array_map(fn ($x) => DutyAttendanceService::sessionName($x['s']), $sessions)));
$bySem = [];
foreach ($page['groups'] as $g) {
    $bySem[(int) $g['semester']][] = $g['program'] !== '' ? $g['program'] : implode(', ', $g['codes']);
}
ksort($bySem);
$sems = array_filter(array_keys($bySem));
$sub = implode(' / ', $shifts) . ' Shift' . (count($sessions) === 1 ? ' Day ' . $roman((int) $sessions[0]['day']) : '')
    . ($sems ? ', Sem ' . implode(', ', array_map($ordinal, $sems)) : '');
$dates = implode(', ', array_map(fn ($x) => ddmmyyyy($x['s']['exam_date']) . (count($shifts) > 1 ? ' (' . DutyAttendanceService::sessionName($x['s']) . ')' : ''), $sessions));
$floor = trim((string) $page['floor']);
$floor = $floor !== '' && stripos($floor, 'floor') === false ? $floor . ' Floor' : $floor;

$cols = max(1, (int) $page['columns']);
$maxDesks = max(1, ...array_map(fn ($r) => (int) $r['desks'], $page['rows']));
$classes = implode('', array_merge(...array_values($bySem)));
$chars = 1;
foreach ($page['rows'] as $row) {
    foreach ($row['cells'] as $col) {
        foreach ($col as $cell) {
            $chars = max($chars, mb_strlen((string) ($cell['roll'] ?? '')));
        }
    }
}
// Everything must fit one page: desk lines share the height left, text follows the column width.
$cellH = min(11, (112 - 5 * intdiv(mb_strlen($classes), 130)) / $maxDesks);
$width = min(273, $cols * 34);
$colW = $width / $cols;
$fs = max(5, min(12, $colW / ($chars * 0.21), $cellH * 1.6));
$nameLen = mb_strlen((string) $page['room_name']);
?>
<html>
<head>
<meta charset="utf-8" />
<style>
  body { font-family: "DejaVu Sans Condensed", sans-serif; color: #000; }
  .hindi { font-family: "lohitdevanagari", sans-serif; }
  .title { text-align: center; font-weight: bold; font-size: 14pt; line-height: 1.35; }
  .dates { text-align: center; font-size: 9.5pt; margin-top: 1mm; }
  table.grid { border-collapse: collapse; margin: 5mm auto 0; width: <?= round($width, 1) ?>mm; }
  table.grid td, table.grid th { border: 0.35mm solid #000; text-align: center; vertical-align: middle; padding: 0 0.5mm; }
  table.grid .head { background: #d9d9d9; font-weight: normal; font-size: 11pt; line-height: 1.4; padding: 1.5mm 3mm; }
  table.grid th.row { background: #d9d9d9; font-size: <?= round(min(11, $fs + 1), 1) ?>pt; padding: 0.8mm 0; }
  table.grid td.seat { font-size: <?= round($fs, 1) ?>pt; height: <?= round($cellH, 1) ?>mm; width: <?= round($colW, 1) ?>mm; }
  table.grid td.none { border: none; }
  table.room { margin: 5mm auto 0; border-collapse: collapse; }
  table.room td { border: 0.35mm solid #000; background: #d9d9d9; font-weight: bold; font-size: <?= $nameLen <= 7 ? 48 : ($nameLen <= 14 ? 36 : 24) ?>pt; padding: 1mm 9mm; text-align: center; }
  .small { font-size: 8pt; margin-top: 2mm; text-align: center; }
</style>
</head>
<body>
  <div class="title">Seating Plan for <?= pdf_text($cycle['title'] . ', ' . $cycle['month_year']) ?><br /><?= e($sub) ?></div>
  <div class="dates"><?= count($sessions) > 1 ? 'Same seats on: ' : '' ?><?= e($dates) ?></div>
  <table class="grid">
    <tr><td class="head" colspan="<?= $cols ?>">
      <?php if ($page['centre'] !== ''): ?><b><?= pdf_text($page['centre']) ?></b><br /><?php endif; ?>
      <b><?= pdf_text(trim($floor . ' ' . $page['room_name'])) ?></b>
      <?php foreach ($bySem as $sem => $names): ?><br /><?php if ($sem): ?><b>Sem <?= (int) $sem ?> :</b> <?php endif; ?><?= pdf_text(implode(', ', $names)) ?><?php endforeach; ?>
    </td></tr>
    <tr>
      <?php foreach ($page['rows'] as $ri => $row): ?><th class="row" colspan="<?= (int) $row['seats'] ?>">ROW <?= $ri + 1 ?></th><?php endforeach; ?>
    </tr>
    <tr>
      <?php foreach ($page['rows'] as $row): foreach ($row['cells'] as $col): ?><th class="row"><?= count(array_filter($col)) ?: '&ndash;' ?></th><?php endforeach; endforeach; ?>
    </tr>
    <?php for ($d = 0; $d < $maxDesks; $d++): ?>
    <tr>
      <?php foreach ($page['rows'] as $row): foreach ($row['cells'] as $col): ?>
        <?php if ($d >= $row['desks']): ?><td class="none"></td><?php else: ?><td class="seat"><?= isset($col[$d]) ? e($col[$d]['roll']) : '' ?></td><?php endif; ?>
      <?php endforeach; endforeach; ?>
    </tr>
    <?php endfor; ?>
  </table>
  <?php if ($page['overflow']): ?>
    <div class="small"><b>Also in this room:</b> <?php foreach ($page['overflow'] as $o): ?><?= e(SeatPlanService::ranges($o['rolls'])) ?>; <?php endforeach; ?></div>
  <?php endif; ?>
  <table class="room"><tr><td><?= pdf_text($page['room_name']) ?></td></tr></table>
  <?php if ($note): ?><div class="small"><?= nl2br(pdf_text($note)) ?></div><?php endif; ?>
</body>
</html>

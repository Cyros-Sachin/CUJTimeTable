<?php
/** @var string|null $logoDataUri */
/** @var array $cycle */
/** @var array $page      one SeatPlanService::pages() entry */
/** @var string $issuedOn */
/** @var string|null $serial */
/** @var string|null $note */

// Roll-wise seating plan of one room in one session (one page). The room is drawn front at the top:
// ROW blocks side by side, one column per seat, one line per desk, the roll number on each seat.
$serial = $serial ?? null;
$note = $note ?? null;
$examTitle = mb_strtoupper($cycle['title']) . ' - ' . $cycle['month_year'];
$s = $page['s'];
$cols = max(1, (int) $page['columns']);
$fs = $cols <= 6 ? 9 : ($cols <= 10 ? 8 : ($cols <= 14 ? 7 : 6));
$maxDesks = max(array_map(fn ($r) => (int) $r['desks'], $page['rows']) ?: [0]);
$groups = $page['groups'];
$missing = array_values(array_filter($groups, fn ($g) => !empty($g['missing'])));
$seatName = static fn (int $c): string => chr(65 + $c);
$progLabel = static fn (array $g): string => $g['program'] !== '' ? $g['program'] . ($g['semester'] ? ' (Sem ' . $g['semester'] . ')' : '') : 'Papers';
?>
<html>
<head>
<meta charset="utf-8" />
<style>
  body { font-family: "DejaVu Sans Condensed", sans-serif; color: #000; font-size: 8pt; }
  .hindi { font-family: "lohitdevanagari", sans-serif; }
  .serif { font-family: "DejaVu Serif", serif; }
  table.letterhead { width: 100%; border-collapse: collapse; }
  table.letterhead td { padding: 0; }
  .l1 { font-size: 10.5pt; font-weight: bold; }
  .l2 { font-size: 10pt; font-weight: bold; }
  .rule { border: none; border-top: 1px solid #000; margin: 3px 0; }
  table.refrow { width: 100%; border-collapse: collapse; font-size: 8.5pt; }
  table.refrow td { padding: 0; }
  table.sess { width: 100%; border-collapse: collapse; margin: 5px 0 4px; }
  table.sess td { background: #dbe4f5; border: 0.5px solid #8a94a6; padding: 5px 7px; font-size: 9pt; }
  table.sess .big { font-weight: bold; color: #1e3a8a; font-size: 10.5pt; }
  .front { text-align: center; font-size: 8pt; color: #333; margin: 4px 0 3px; letter-spacing: 1px; }
  table.grid { border-collapse: collapse; margin: 0 auto; }
  table.grid th { background: #dce5f5; border: 0.5px solid #6b7280; padding: 3px 4px; font-size: <?= $fs ?>pt; text-align: center; }
  table.grid th.seat { background: #eef2fa; font-weight: normal; font-size: <?= max(6, $fs - 1) ?>pt; }
  table.grid td { border: 0.5px solid #6b7280; padding: 3px 5px; font-size: <?= $fs ?>pt; text-align: center; white-space: nowrap; }
  table.grid td.desk { background: #f3f4f6; color: #444; font-size: <?= max(6, $fs - 1) ?>pt; }
  table.grid td.none, table.grid th.none { border: none; background: none; }
  table.grid td.aisle, table.grid th.aisle { border: none; background: none; width: 3mm; padding: 0; }
  table.grid td.empty { color: #9ca3af; }
  table.grid tr.tot td { background: #eef2f9; font-weight: bold; font-size: <?= max(6, $fs - 1) ?>pt; }
  .tag { font-size: <?= max(5, $fs - 2.5) ?>pt; color: #374151; vertical-align: super; }
  .roll { font-weight: bold; }
  table.legend { width: 100%; border-collapse: collapse; margin-top: 8px; }
  table.legend th { background: #dce5f5; border: 0.5px solid #6b7280; padding: 3px 4px; font-size: 7.5pt; }
  table.legend td { border: 0.5px solid #6b7280; padding: 3px 4px; font-size: 7.5pt; vertical-align: top; }
  td.sw { text-align: center; font-weight: bold; width: 6%; }
  .muted { color: #555; }
  .warn { margin-top: 5px; font-size: 7.2pt; color: #92400e; }
  table.sign { width: 100%; border-collapse: separate; border-spacing: 18px 0; margin-top: 26px; }
  table.sign td { vertical-align: top; border-top: 0.6px solid #000; padding: 3px 0 0; font-size: 8pt; text-align: center; }
  .doc-note { margin-top: 5px; font-size: 7.6pt; }
</style>
</head>
<body>
  <table class="letterhead">
    <tr>
      <td style="width:10%; text-align:left; vertical-align:middle;"><?php if ($logoDataUri): ?><img src="<?= e($logoDataUri) ?>" style="height:30px" /><?php endif; ?></td>
      <td style="width:80%; text-align:center; vertical-align:middle;" class="serif">
        <div class="l1 hindi">जम्मू केंद्रीय विश्वविद्यालय</div>
        <div class="l2">Central University of Jammu</div>
      </td>
      <td style="width:10%;"></td>
    </tr>
  </table>
  <hr class="rule" />
  <table class="refrow serif">
    <tr>
      <td style="text-align:left; width:25%"><?= $serial !== null ? e($serial) : e('CUJ/Exam/Seating/' . date('Y', strtotime($issuedOn)) . '/') ?></td>
      <td style="text-align:center; font-weight:bold; font-size:10pt;">SEATING PLAN &middot; <?= pdf_text($examTitle) ?></td>
      <td style="text-align:right; width:25%"><?= e(long_date($issuedOn)) ?></td>
    </tr>
  </table>
  <table class="sess">
    <tr>
      <td style="width:36%"><span class="big"><?= e(ddmmyyyy($s['exam_date'])) ?> (<?= e($s['weekday']) ?>)</span> &nbsp;&middot;&nbsp; <?= e(\App\Services\DutyAttendanceService::sessionName($s)) ?> &middot; <?= e($s['time_slot_label']) ?></td>
      <td style="width:38%"><span class="big"><?= pdf_text($page['room']) ?></span><?php if ($page['floor'] !== ''): ?> &middot; <?= pdf_text($page['floor']) ?><?php endif; ?><?php if ($page['centre'] !== ''): ?><br /><span class="muted">Centre: <?= pdf_text($page['centre']) ?></span><?php endif; ?></td>
      <td><b><?= (int) $page['students'] ?> students</b> &middot; <?= count($page['rows']) ?> row(s) &middot; <?= (int) $page['seats'] ?> seats</td>
    </tr>
  </table>

  <div class="front">&#9650; FRONT (BOARD / INVIGILATOR) &#9650;</div>
  <table class="grid">
    <thead>
      <tr>
        <th class="none"></th>
        <?php foreach ($page['rows'] as $ri => $row): ?>
          <?php if ($ri > 0): ?><th class="aisle"></th><?php endif; ?>
          <th colspan="<?= (int) $row['seats'] ?>">ROW <?= $ri + 1 ?></th>
        <?php endforeach; ?>
      </tr>
      <tr>
        <th class="seat">Desk</th>
        <?php foreach ($page['rows'] as $ri => $row): ?>
          <?php if ($ri > 0): ?><th class="aisle"></th><?php endif; ?>
          <?php for ($c = 0; $c < $row['seats']; $c++): ?><th class="seat">Seat <?= $seatName($c) ?></th><?php endfor; ?>
        <?php endforeach; ?>
      </tr>
    </thead>
    <tbody>
    <?php for ($d = 0; $d < $maxDesks; $d++): ?>
      <tr>
        <td class="desk"><?= $d + 1 ?></td>
        <?php foreach ($page['rows'] as $ri => $row): ?>
          <?php if ($ri > 0): ?><td class="aisle"></td><?php endif; ?>
          <?php for ($c = 0; $c < $row['seats']; $c++):
              if ($d >= $row['desks']): ?><td class="none"></td><?php continue; endif;
              $cell = $row['cells'][$c][$d];
              if ($cell === null): ?><td class="empty">&ndash;</td><?php continue; endif;
              $g = $groups[$cell['g']]; ?>
            <td style="background:<?= e($g['colour']) ?>"><span class="roll"><?= e($cell['roll']) ?></span><?php if (count($groups) > 1): ?> <span class="tag"><?= e($g['tag']) ?></span><?php endif; ?></td>
          <?php endfor; ?>
        <?php endforeach; ?>
      </tr>
    <?php endfor; ?>
      <tr class="tot">
        <td class="desk">Total</td>
        <?php foreach ($page['rows'] as $ri => $row): ?>
          <?php if ($ri > 0): ?><td class="aisle"></td><?php endif; ?>
          <?php for ($c = 0; $c < $row['seats']; $c++): ?><td><?= count(array_filter($row['cells'][$c])) ?></td><?php endfor; ?>
        <?php endforeach; ?>
      </tr>
    </tbody>
  </table>

  <table class="legend">
    <thead>
      <tr>
        <th style="width:6%"><?= count($groups) > 1 ? 'Mark' : '' ?></th>
        <th style="width:23%">Programme / Semester</th>
        <th style="width:18%">Paper</th>
        <th style="width:8%">Seated</th>
        <th>Roll numbers in this room</th>
        <th style="width:16%">Absent (roll nos.)</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($groups as $g): ?>
      <tr>
        <td class="sw" style="background:<?= e($g['colour']) ?>"><?= count($groups) > 1 ? e($g['tag']) : '' ?></td>
        <td><b><?= pdf_text($progLabel($g)) ?></b></td>
        <td><?php foreach ($g['codes'] as $i => $code): ?><div><b><?= e($code) ?></b><?php if (($g['names'][$i] ?? '') !== ''): ?> <span class="muted"><?= pdf_text($g['names'][$i]) ?></span><?php endif; ?></div><?php endforeach; ?></td>
        <td style="text-align:center"><b><?= (int) $g['seated'] ?></b></td>
        <td><?= e($g['range']) ?></td>
        <td></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <?php if ($page['overflow']): ?>
    <div class="warn"><b>Seated in this room but not on the plan</b> (more students than the room's seats, or more of one paper than it can keep apart):
      <?php foreach ($page['overflow'] as $o): ?><?= count($groups) > 1 ? '[' . e($groups[$o['g']]['tag']) . '] ' : '' ?><?= e(\App\Services\SeatPlanService::ranges($o['rolls'])) ?>; <?php endforeach; ?></div>
  <?php endif; ?>
  <?php $noList = array_filter($missing, fn ($g) => !$g['has_list']); $short = array_filter($missing, fn ($g) => $g['has_list']); ?>
  <?php if ($noList): ?>
    <div class="warn">No roll list uploaded for <?= pdf_text(implode(', ', array_map($progLabel, $noList))) ?>: those seats show serial numbers.</div>
  <?php endif; ?>
  <?php if ($short): ?>
    <div class="warn">The roll list ran out for <?= pdf_text(implode(', ', array_map(fn ($g) => $progLabel($g) . ' (' . (int) $g['missing'] . ' seat' . ($g['missing'] > 1 ? 's' : '') . ')', $short))) ?>: those seats show serial numbers. Check the list in Duties &gt; Seating plan.</div>
  <?php endif; ?>
  <?php if ($page['plain']): ?>
    <div class="warn">This room's desk rows are not in Admin &gt; Rooms &amp; Capacity: shown one seat per desk, ten desks a row.</div>
  <?php endif; ?>
  <?php if ($note): ?><div class="doc-note"><?= nl2br(pdf_text($note)) ?></div><?php endif; ?>

  <table class="sign">
    <tr>
      <?php $inv = $page['invigilators'] ?: [['name' => '', 'employee_code' => ''], ['name' => '', 'employee_code' => '']]; ?>
      <?php $w = (int) floor(100 / (count($inv) + 1)); foreach ($inv as $a): ?>
        <td style="width:<?= $w ?>%"><div>Invigilator<?= $a['name'] !== '' ? ': ' . pdf_text($a['name']) : '' ?></div></td>
      <?php endforeach; ?>
      <td style="width:<?= $w ?>%"><div>Deputy Superintendent</div></td>
    </tr>
  </table>
</body>
</html>

<?php
/** @var string|null $logoDataUri */
/** @var array $cycle */
/** @var array $sections  each: for (who it is for), person (?array name/designation/department_name), centre (?string), rows (DutyAttendanceService::centreSummary) */
/** @var array|null $superintendent */
/** @var string|null $dateLabel  "15-12-2026" when limited to one day */
/** @var string|null $issuedOn */
/** @var string|null $serial */
/** @var string|null $note */
/** @var string|null $tag */

$issuedOn = $issuedOn ?? date('Y-m-d');
$who = function (?array $p): string {
    if (!$p) {
        return 'Not assigned';
    }
    $bits = array_filter([$p['designation'] ?? null, $p['department_name'] ?? null]);
    return e($p['name']) . ($bits ? ' <span class="muted">(' . e(implode(', ', $bits)) . ')</span>' : '');
};
$cnt = function (int $have, int $need): string {
    if ($need > $have) {
        return '<span class="short">' . $have . ' / ' . $need . '</span>';
    }
    return (string) $have;
};
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<style>
  body { font-family: "DejaVu Sans Condensed", sans-serif; color: #000; font-size: 9pt; }
  .hindi { font-family: "lohitdevanagari", sans-serif; }
  .serif { font-family: "DejaVu Serif", serif; }
  table.letterhead { width: 100%; border-collapse: collapse; }
  table.letterhead td { padding: 0; }
  .l1 { font-size: 15px; font-weight: bold; }
  .l2 { font-size: 14px; font-weight: bold; }
  .l3 { font-size: 10px; }
  .rule { border: none; border-top: 1.5px solid #000; margin: 4px 0; }
  table.refrow { width: 100%; border-collapse: collapse; font-size: 9.5pt; margin: 2px 0 4px; }
  table.refrow td { padding: 0; }
  .title { text-align: center; font-weight: bold; text-decoration: underline; font-size: 11.5pt; margin: 4px 0 2px; }
  .tag { text-align: center; font-weight: bold; font-size: 10pt; margin-bottom: 2px; }
  table.for { width: 100%; border-collapse: collapse; margin: 6px 0 6px; }
  table.for td { border: 0.6px solid #1e3a8a; padding: 4px 6px; font-size: 9pt; }
  table.for td.k { background: #1e3a8a; color: #fff; font-weight: bold; width: 22%; }
  table.tot { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
  table.tot td { border: 0.6px solid #8a94a6; text-align: center; padding: 4px 2px; width: 16.6%; }
  table.tot .n { font-size: 13pt; font-weight: bold; color: #1e3a8a; }
  table.tot .l { font-size: 7.6pt; color: #444; }
  table.sum { width: 100%; border-collapse: collapse; }
  table.sum th, table.sum td { border: 0.5px solid #8a94a6; padding: 3px 5px; }
  table.sum thead th { background: #1e3a8a; color: #fff; text-align: center; font-size: 8.6pt; }
  table.sum tr { page-break-inside: avoid; }
  tr.day td { background: #dbe4f5; font-weight: bold; color: #1e3a8a; font-size: 9.4pt; border-top: 1px solid #1e3a8a; }
  tr.daytot td { background: #f1f4f9; font-weight: bold; }
  tr.grand td { background: #1e3a8a; color: #fff; font-weight: bold; }
  td.c { text-align: center; }
  .muted { color: #666; font-size: 0.92em; }
  .re { color: #b26b00; font-size: 0.85em; }
  .short { color: #b91c1c; font-weight: bold; }
  .legend { margin-top: 6px; font-size: 7.8pt; color: #444; }
  .doc-note { margin-top: 8px; font-size: 8.5pt; }
</style>
</head>
<body>
<?php foreach (array_values($sections) as $si => $sec):
    $rows = $sec['rows'];
    $showCentre = $sec['centre'] === null;
    $days = [];
    foreach ($rows as $r) {
        $days[$r['date']][] = $r;
    }
    $t = ['rooms' => 0, 'papers' => 0, 'students' => 0, 'inv' => 0, 'inv_need' => 0, 'res' => 0, 'res_need' => 0];
    foreach ($rows as $r) {
        foreach ($t as $k => $_) {
            $t[$k] += $r[$k];
        }
    }
    $sessions = count(array_unique(array_map(fn ($r) => $r['date'] . $r['label'] . ($r['reappear'] ? 'R' : ''), $rows)));
    $cols = $showCentre ? 9 : 7;
?>
  <?php if ($si > 0): ?><pagebreak /><?php endif; ?>
  <table class="letterhead">
    <tr>
      <td style="width:14%; text-align:left; vertical-align:middle;"><?php if ($logoDataUri): ?><img src="<?= e($logoDataUri) ?>" style="height:56px" /><?php endif; ?></td>
      <td style="width:72%; text-align:center; vertical-align:middle;" class="serif">
        <div class="l1 hindi">जम्मू केंद्रीय विश्वविद्यालय</div>
        <div class="l2">Central University of Jammu</div>
        <div class="l3">Rahya-Suchani (Bagla), Samba-181143, Jammu</div>
      </td>
      <td style="width:14%;"></td>
    </tr>
  </table>
  <hr class="rule" />
  <table class="refrow serif">
    <tr>
      <td style="text-align:left"><?= $serial !== null ? e($serial) : '' ?></td>
      <td style="text-align:right"><?= e(long_date($issuedOn)) ?></td>
    </tr>
  </table>
  <div class="title serif"><?= $showCentre ? 'CENTRE-WISE SUMMARY' : 'CENTRE SUMMARY' ?> &ndash; <?= pdf_text(mb_strtoupper($cycle['title'] . ' - ' . $cycle['month_year'])) ?></div>
  <?php if ($tag !== null && $tag !== ''): ?><div class="tag serif">(<?= pdf_text($tag) ?>)</div><?php endif; ?>

  <table class="for">
    <tr><td class="k"><?= e($sec['for']) ?></td><td><?= $who($sec['person']) ?></td></tr>
    <?php if (!$showCentre): ?><tr><td class="k">Centre</td><td><b><?= e($sec['centre']) ?></b></td></tr><?php endif; ?>
    <?php if (!$showCentre && $superintendent): ?><tr><td class="k">Superintendent</td><td><?= $who($superintendent) ?></td></tr><?php endif; ?>
    <?php if ($dateLabel !== null): ?><tr><td class="k">Day</td><td><?= e($dateLabel) ?></td></tr><?php endif; ?>
  </table>

  <table class="tot">
    <tr>
      <td><div class="n"><?= count($days) ?></div><div class="l">Days</div></td>
      <td><div class="n"><?= $sessions ?></div><div class="l">Sessions</div></td>
      <td><div class="n"><?= $t['rooms'] ?></div><div class="l">Room-sessions</div></td>
      <td><div class="n"><?= $t['students'] ?></div><div class="l">Students (total)</div></td>
      <td><div class="n"><?= $t['inv'] ?></div><div class="l">Invigilator duties</div></td>
      <td><div class="n"><?= $t['res'] ?></div><div class="l">Reserve duties</div></td>
    </tr>
  </table>

  <?php if (!$rows): ?>
    <p>No sessions for this centre<?= $dateLabel !== null ? ' on ' . e($dateLabel) : '' ?>.</p>
  <?php else: ?>
  <table class="sum">
    <thead>
      <tr>
        <th style="width:15%">Session</th>
        <?php if ($showCentre): ?><th>Centre</th><th>Deputy Supdt.</th><?php endif; ?>
        <th style="width:8%">Rooms</th><th style="width:8%">Papers</th><th style="width:9%">Students</th>
        <th style="width:11%">Invigilators</th><th style="width:9%">Reserves</th>
        <?php if (!$showCentre): ?><th style="width:20%">Signature</th><?php endif; ?>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($days as $date => $dayRows):
          $d = ['rooms' => 0, 'papers' => 0, 'students' => 0, 'inv' => 0, 'res' => 0];
      ?>
      <tr class="day"><td colspan="<?= $cols ?>"><?= e(ddmmyyyy($date)) ?> (<?= e($dayRows[0]['weekday']) ?>)</td></tr>
        <?php foreach ($dayRows as $r):
            foreach ($d as $k => $_) {
                $d[$k] += $r[$k];
            }
        ?>
        <tr>
          <td><?= e($r['session']) ?> <span class="muted"><?= e($r['label']) ?></span><?php if ($r['reappear']): ?><br /><span class="re">Re-appear</span><?php endif; ?></td>
          <?php if ($showCentre): ?><td><b><?= e($r['centre']) ?></b></td><td><?= $r['deputy'] !== null ? e($r['deputy']) : '<span class="muted">&ndash;</span>' ?></td><?php endif; ?>
          <td class="c"><?= $r['rooms'] ?: '&ndash;' ?></td>
          <td class="c"><?= $r['papers'] ?: '&ndash;' ?></td>
          <td class="c"><?= $r['students'] ?></td>
          <td class="c"><?= $cnt($r['inv'], $r['inv_need']) ?></td>
          <td class="c"><?= $r['res'] || $r['res_need'] ? $cnt($r['res'], $r['res_need']) : '&ndash;' ?></td>
          <?php if (!$showCentre): ?><td></td><?php endif; ?>
        </tr>
        <?php endforeach; ?>
        <?php if (count($dayRows) > 1): ?>
        <tr class="daytot">
          <td<?= $showCentre ? ' colspan="3"' : '' ?>>Day total</td>
          <td class="c"><?= $d['rooms'] ?></td><td class="c"><?= $d['papers'] ?></td><td class="c"><?= $d['students'] ?></td>
          <td class="c"><?= $d['inv'] ?></td><td class="c"><?= $d['res'] ?></td>
          <?php if (!$showCentre): ?><td></td><?php endif; ?>
        </tr>
        <?php endif; ?>
      <?php endforeach; ?>
      <tr class="grand">
        <td<?= $showCentre ? ' colspan="3"' : '' ?>>Total</td>
        <td class="c"><?= $t['rooms'] ?></td><td class="c"><?= $t['papers'] ?></td><td class="c"><?= $t['students'] ?></td>
        <td class="c"><?= $t['inv'] ?></td><td class="c"><?= $t['res'] ?></td>
        <?php if (!$showCentre): ?><td></td><?php endif; ?>
      </tr>
    </tbody>
  </table>
  <div class="legend">Papers = distinct course codes written in the centre that session. Invigilators / Reserves = teachers posted; shown as <span class="short">posted / needed</span> when short.</div>
  <?php endif; ?>
  <?php if ($note !== null && $note !== ''): ?><div class="doc-note"><?= nl2br(pdf_text($note)) ?></div><?php endif; ?>
<?php endforeach; ?>
</body>
</html>

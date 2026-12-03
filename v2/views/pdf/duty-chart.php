<?php
/** @var string|null $logoDataUri */
/** @var string|null $signatureDataUri */
/** @var string $controllerName */
/** @var string $controllerTitle */
/** @var array $cycle */
/** @var array $slots       DutyService::overview()['slots'] */
/** @var array|null $superintendent  DutyService::overview()['superintendent'] */
/** @var array $centreDeputies       DutyService::overview()['centre_deputies'] */
/** @var array $reappear             DutyService::overview()['reappear'] (hand-assigned re-appear sessions) */
/** @var string $issuedOn */
/** @var string|null $serial */
/** @var string|null $note */

// One clean table: a column per field, one row per room, a shaded header row per session.
// Column headings repeat on every page (thead).
$serial = $serial ?? null;
$note = $note ?? null;
$superintendent = $superintendent ?? null;
$reappear = $reappear ?? [];
$totReappear = array_sum(array_map(fn ($r) => count($r['invigilators']), $reappear));
$centreDeputies = array_values(array_filter($centreDeputies ?? [], fn ($c) => $c['in_use'] || $c['deputy'] !== null));
$invCols = 2;
foreach ($slots as $s) {
    foreach ($s['rooms'] as $r) {
        $invCols = max($invCols, count($r['invigilators']));
    }
}
$invCols = min($invCols, 4);
$cols = 4 + $invCols;
$invW = round(64 / $invCols, 2);
$title = 'INVIGILATION DUTY CHART - ' . mb_strtoupper($cycle['title']) . ' - ' . $cycle['month_year'];

$person = static fn (array $a): string => pdf_text($a['name']) . ' <span class="code">(' . e($a['employee_code']) . ')</span>';
$inline = static fn (array $list): string => $list ? implode(' &nbsp;&middot;&nbsp; ', array_map($person, $list)) : '<span class="muted">&mdash;</span>';

// One centre line: "Deputy Supdt.: X  |  Reserve: A, B", with what is still missing.
$staffLine = static function (array $list, int $required) use ($person): string {
    $out = $list ? implode(', ', array_map($person, $list)) : '';
    $missing = $required - count($list);
    if ($missing > 0) {
        $out .= ($out !== '' ? ', ' : '') . '<span class="short">' . $missing . ' not assigned</span>';
    }
    return $out !== '' ? $out : '<span class="muted">&mdash;</span>';
};

$totRooms = 0;
$totInv = 0;
$totRes = 0;
$totShort = 0;
foreach ($slots as $s) {
    $totRooms += count($s['rooms']);
    $totInv += count($s['invigilators']);
    $totRes += count($s['reserves']);
    $totShort += $s['shortfall'] + $s['reserve_shortfall'];
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<style>
  body { font-family: "DejaVu Sans Condensed", sans-serif; color: #000; font-size: 8.4pt; }
  .hindi { font-family: "lohitdevanagari", sans-serif; }
  .serif { font-family: "DejaVu Serif", serif; }
  table.letterhead { width: 100%; border-collapse: collapse; }
  table.letterhead td { padding: 0; }
  .l1 { font-size: 11.5pt; font-weight: bold; }
  .l2 { font-size: 11pt; font-weight: bold; }
  .l3 { font-size: 7.5pt; }
  .rule { border: none; border-top: 1px solid #000; margin: 2px 0; }
  table.refrow { width: 100%; border-collapse: collapse; font-size: 9pt; }
  table.refrow td { padding: 0; }
  .title { text-align: center; font-weight: bold; font-size: 10pt; margin: 2px 0 1px; }
  .summary { text-align: center; font-size: 8.5pt; color: #444; margin-bottom: 4px; }
  table.chart { width: 100%; border-collapse: collapse; }
  table.chart th, table.chart td { border: 0.5px solid #8a94a6; padding: 3px 5px; vertical-align: middle; }
  table.chart thead th { background: #1e3a8a; color: #fff; font-size: 8.6pt; text-align: center; border-color: #1e3a8a; }
  table.chart tr { page-break-inside: avoid; }
  tr.sess td { background: #dbe4f5; font-size: 8.8pt; padding: 4px 6px; border-top: 1px solid #1e3a8a; }
  tr.sess .when { font-weight: bold; color: #1e3a8a; font-size: 9.4pt; }
  tr.sess .meta { color: #333; }
  tr.res td { background: #f3f6fb; font-size: 8.2pt; }
  tr.ctr td { background: #eef2f9; font-size: 8.2pt; border-top: 0.8px solid #5b6b8c; }
  tr.ctr .cname { font-weight: bold; color: #1e3a8a; }
  tr.ctr .lbl { font-weight: bold; }
  table.roles { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
  table.roles td { border: 0.5px solid #8a94a6; padding: 3px 5px; font-size: 8.2pt; vertical-align: top; }
  table.roles td.rh { background: #1e3a8a; color: #fff; font-weight: bold; }
  tr.alt td { background: #fafbfd; }
  .section { font-weight: bold; font-size: 9.6pt; color: #1e3a8a; margin: 10px 0 3px; }
  td.papers { font-size: 7.6pt; }
  td.c { text-align: center; }
  td.rm { font-weight: bold; }
  td.crs .pgc { font-size: 0.85em; color: #333; margin-top: 2px; }
  td.rm .fl { font-weight: normal; font-size: 0.85em; color: #444; }
  td.crs { font-size: 7.6pt; color: #333; }
  .code { color: #666; font-size: 7.4pt; }
  .muted { color: #aaa; }
  .short { color: #b91c1c; font-weight: bold; }
  table.footer { width: 100%; border-collapse: collapse; margin-top: 10px; }
  table.footer td { vertical-align: top; padding: 0; font-size: 8.5pt; }
  .sign-block { text-align: center; }
  .sign-block img { height: 34px; }
  .doc-note { margin-top: 6px; font-size: 8pt; }
</style>
</head>
<body>
  <table class="letterhead">
    <tr>
      <td style="width:12%; text-align:left; vertical-align:middle;"><?php if ($logoDataUri): ?><img src="<?= e($logoDataUri) ?>" style="height:36px" /><?php endif; ?></td>
      <td style="width:76%; text-align:center; vertical-align:middle;" class="serif">
        <div class="l1 hindi">जम्मू केंद्रीय विश्वविद्यालय</div>
        <div class="l2">Central University of Jammu</div>
        <div class="l3">Rahya-Suchani (Bagla), Samba-181143, Jammu</div>
      </td>
      <td style="width:12%;"></td>
    </tr>
  </table>
  <hr class="rule" />
  <table class="refrow serif">
    <tr>
      <td style="text-align:left"><?= $serial !== null ? e($serial) : e('CUJ/Exam/Invigilation/' . date('Y', strtotime($issuedOn)) . '/') ?></td>
      <td style="text-align:center; font-weight:bold; font-size:10.5pt;"><?= pdf_text($title) ?></td>
      <td style="text-align:right"><?= e(long_date($issuedOn)) ?></td>
    </tr>
  </table>
  <div class="summary">
    <?= count($slots) ?> sessions &middot; <?= $totRooms ?> rooms &middot; <?= $totInv ?> invigilator duties<?php if ($totRes): ?> &middot; <?= $totRes ?> reserve duties<?php endif; ?><?php if ($reappear): ?> &middot; <?= count($reappear) ?> re-appear sessions (<?= $totReappear ?> duties)<?php endif; ?>
    <?php if ($totShort): ?> &middot; <span class="short"><?= $totShort ?> unfilled</span><?php endif; ?>
  </div>

  <table class="roles">
    <tr>
      <td class="rh" style="width:16%">Superintendent<br /><span class="muted" style="font-weight:normal">(whole examination)</span></td>
      <td colspan="<?= max(1, count($centreDeputies)) ?>"><?= $superintendent ? $person($superintendent) : '<span class="short">Not assigned</span>' ?></td>
    </tr>
    <?php if ($centreDeputies): ?>
    <tr>
      <td class="rh">Deputy Superintendents<br /><span class="muted" style="font-weight:normal">(one per centre, all sessions)</span></td>
      <?php foreach ($centreDeputies as $cd): ?>
      <td><b><?= pdf_text($cd['centre']) ?></b><?php if ($cd['in_use']): ?> <span class="muted">(<?= (int) $cd['days'] ?> days)</span><?php endif; ?><br />
        <?= $cd['deputy'] ? $person($cd['deputy']) : '<span class="short">Not assigned</span>' ?></td>
      <?php endforeach; ?>
    </tr>
    <?php endif; ?>
  </table>

  <table class="chart">
    <thead>
      <tr>
        <th style="width:4%">S.No.</th>
        <th style="width:13%">Room / Class</th>
        <th style="width:5%">Students</th>
        <th style="width:14%">Course Codes</th>
        <?php for ($i = 1; $i <= $invCols; $i++): ?><th style="width:<?= $invW ?>%">Invigilator <?= $i ?></th><?php endfor; ?>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($slots as $s):
        $short = $s['shortfall'] + $s['reserve_shortfall']; ?>
      <tr class="sess">
        <td colspan="<?= $cols ?>">
          <span class="when"><?= e(ddmmyyyy($s['exam_date'])) ?> (<?= e($s['weekday']) ?>) &nbsp;&middot;&nbsp; <?= e($s['time_slot_label']) ?></span>
          <span class="meta">&nbsp;&nbsp;|&nbsp; <?= (int) $s['paper_count'] ?> papers &middot; <?= (int) $s['total_students'] ?> students<?php if ($s['has_seating']): ?> &middot; <?= count($s['rooms']) ?> rooms<?php endif; ?> &middot; <?= (int) $s['required'] ?> invigilators<?php if ($s['has_seating']): ?> &middot; <?= count($s['centres']) ?> centre(s)<?php endif; ?></span>
          <?php if ($short): ?>&nbsp;&middot; <span class="short"><?= $short ?> unfilled</span><?php endif; ?>
        </td>
      </tr>
      <?php if ($s['has_seating']):
          $sn = 0;
          foreach ($s['centres'] as $c):
            $cRooms = array_values(array_filter($s['rooms'], fn ($r) => $r['centre'] === $c['centre'])); ?>
        <tr class="ctr">
          <td colspan="<?= $cols ?>">
            <span class="cname">Centre: <?= pdf_text((string) $c['centre']) ?></span>
            <span class="muted">(<?= (int) $c['rooms'] ?> rooms &middot; <?= (int) $c['students'] ?> students)</span>
            &nbsp;&nbsp;<span class="lbl">Deputy Superintendent:</span> <?= $c['deputy'] ? $person($c['deputy']) : '<span class="short">Not assigned</span>' ?>
            &nbsp;&nbsp;|&nbsp; <span class="lbl">Reserve:</span> <?= $staffLine($c['reserves'], $c['reserve_required']) ?>
          </td>
        </tr>
          <?php foreach ($cRooms as $room):
              $inv = $room['invigilators'];
              $extra = array_slice($inv, $invCols);
              $sn++; ?>
        <tr<?= $sn % 2 === 0 ? ' class="alt"' : '' ?>>
          <td class="c"><?= $sn ?></td>
          <td class="rm"><?= pdf_text($room['room']) ?><?php if (($room['floor'] ?? '') !== ''): ?><div class="fl"><?= pdf_text($room['floor']) ?></div><?php endif; ?></td>
          <td class="c"><?= (int) $room['students'] ?></td>
          <td class="crs"><?= !empty($room['courses']) ? e(implode(', ', array_column($room['courses'], 'code'))) : '<span class="muted">&ndash;</span>' ?>
            <?php $pc = \App\Services\DutyService::programCounts($room['programs'] ?? []); if ($pc): ?><div class="pgc"><?= implode('<br />', array_map('pdf_text', $pc)) ?><?php if (count($pc) > 1): ?><br /><b>Total: <?= (int) $room['students'] ?></b><?php endif; ?></div><?php endif; ?></td>
          <?php for ($i = 0; $i < $invCols; $i++): ?>
            <td>
              <?php if (isset($inv[$i])): ?><?= $person($inv[$i]) ?><?php if ($i === $invCols - 1 && $extra): ?>, <?= implode(', ', array_map($person, $extra)) ?><?php endif; ?>
              <?php elseif ($i < $room['required']): ?><span class="short">Not assigned</span>
              <?php else: ?><span class="muted">&ndash;</span><?php endif; ?>
            </td>
          <?php endfor; ?>
        </tr>
          <?php endforeach; ?>
        <?php endforeach; ?>
        <?php if ($s['unroomed']): ?>
        <tr><td></td><td class="rm">No room yet</td><td colspan="<?= $cols - 2 ?>"><?= $inline($s['unroomed']) ?></td></tr>
        <?php endif; ?>
      <?php else:
          $c = $s['centres'][0] ?? ['reserves' => $s['reserves'], 'reserve_required' => 0]; ?>
        <tr><td></td><td class="rm">Invigilators</td><td colspan="<?= $cols - 2 ?>"><?= $inline($s['invigilators']) ?></td></tr>
        <?php if ($c['reserves'] || $c['reserve_required']): ?>
        <tr class="res"><td></td><td class="rm">Reserve</td><td colspan="<?= $cols - 2 ?>"><?= $staffLine($c['reserves'], $c['reserve_required']) ?></td></tr>
        <?php endif; ?>
      <?php endif; ?>
    <?php endforeach; ?>
    </tbody>
  </table>

  <?php if ($reappear): ?>
  <div class="section">Re-appear Examinations (duties assigned by the Examination Branch)</div>
  <table class="chart">
    <thead>
      <tr>
        <th style="width:4%">S.No.</th>
        <th style="width:15%">Date &amp; Session</th>
        <th style="width:45%">Papers (Course &middot; Programme &middot; Semester &middot; Students)</th>
        <th style="width:6%">Students</th>
        <th style="width:30%">Invigilators</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($reappear as $i => $rs): ?>
      <tr<?= $i % 2 === 1 ? ' class="alt"' : '' ?>>
        <td class="c"><?= $i + 1 ?></td>
        <td><b><?= e(ddmmyyyy($rs['exam_date'])) ?></b> (<?= e($rs['weekday']) ?>)<br /><?= e($rs['time_slot_label']) ?></td>
        <td class="papers"><?= implode('<br />', array_map(static fn ($p) => '<b>' . e($p['course_code']) . '</b> ' . pdf_text($p['course_name'])
            . ' <span class="code">&middot; ' . pdf_text($p['program']) . ' &middot; Sem ' . (int) $p['semester'] . ' &middot; ' . (int) $p['students'] . '</span>', $rs['papers'])) ?></td>
        <td class="c"><?= (int) $rs['total_students'] ?></td>
        <td><?= $rs['invigilators'] ? implode('<br />', array_map($person, $rs['invigilators'])) : '<span class="short">Not assigned</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <table class="footer serif">
    <tr>
      <td style="width:60%;"></td>
      <td class="sign-block" style="width:40%;">
        <?php if ($signatureDataUri): ?><img src="<?= e($signatureDataUri) ?>" /><?php endif; ?>
        <?php if ($controllerName): ?><div style="font-weight:bold"><?= nl2br(pdf_text($controllerName)) ?></div><?php endif; ?>
        <div style="font-weight:bold"><?= e($controllerTitle) ?></div>
      </td>
    </tr>
  </table>
  <?php if ($note !== null && $note !== ''): ?>
  <div class="doc-note serif"><?= nl2br(pdf_text($note)) ?></div>
  <?php endif; ?>
</body>
</html>

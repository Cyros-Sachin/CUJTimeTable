<?php
/** @var string|null $logoDataUri */
/** @var string|null $signatureDataUri */
/** @var string $controllerName */
/** @var string $controllerTitle */
/** @var array $cycle */
/** @var array $pages       DutyAttendanceService::pages() */
/** @var array|null $superintendent */
/** @var string $issuedOn */
/** @var string|null $serial */
/** @var string|null $note */

// Invigilator attendance sheet: one page per centre per session (plus one per re-appear session).
// Pages are separated by <!--PDF-CHUNK--> so PdfService can write them to mPDF one at a time.
$serial = $serial ?? null;
$note = $note ?? null;
$superintendent = $superintendent ?? null;
$examTitle = mb_strtoupper($cycle['title']) . ' - ' . $cycle['month_year'];

$person = static fn (array $a): string => '<div class="nm">' . pdf_text($a['name']) . '</div><div class="code">' . e($a['employee_code'])
    . (!empty($a['department_code']) ? ' &middot; ' . e($a['department_code']) : '') . '</div>';
$blank = '<td class="blank"></td>';
// One entry per course + programme + semester: "CODE Name" over "Programme - Sem N".
$courses = static fn (array $lines): string => implode('', array_map(static fn (array $l): string => '<div class="cl"><b>' . e($l[0]) . '</b> '
    . pdf_text($l[1]) . '<div class="pg">' . pdf_text($l[2]) . ($l[3] !== '' ? ' &middot; Sem ' . e((string) $l[3]) : '')
    . (($l[4] ?? '') !== '' ? ' &middot; <b>' . (int) $l[4] . ' students</b>' : '') . '</div></div>', $lines));
?>
<!doctype html>
<html lang="en">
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
  table.sess { width: 100%; border-collapse: collapse; margin: 5px 0 6px; }
  table.sess td { background: #dbe4f5; border: 0.5px solid #8a94a6; padding: 5px 7px; font-size: 9pt; }
  table.sess .big { font-weight: bold; color: #1e3a8a; font-size: 10pt; }
  table.att { width: 100%; border-collapse: collapse; }
  table.att th, table.att td { border: 0.5px solid #6b7280; padding: 4px 4px; vertical-align: middle; }
  table.att thead th { background: #1e3a8a; color: #fff; font-size: 7pt; line-height: 1.15; text-align: center; border-color: #1e3a8a; padding: 4px 2px; }
  table.att thead th.fill { background: #3b5bab; }
  table.att tbody td { height: 38px; }
  td.c { text-align: center; }
  td.rm { font-weight: bold; font-size: 7.8pt; }
  td.rm .fl { font-weight: normal; font-size: 6.4pt; color: #444; margin-top: 2px; }
  td.crs { font-size: 6.6pt; color: #222; line-height: 1.2; }
  td.crs .cl { padding: 1px 0; border-bottom: 0.3px dotted #9aa3b2; }
  td.crs .pg { color: #555; font-size: 6pt; }
  .nm { font-weight: bold; font-size: 7.8pt; line-height: 1.2; }
  .code { color: #555; font-size: 6.6pt; line-height: 1.2; margin-top: 1px; }
  tr.tot td { background: #eef2f9; font-weight: bold; height: 22px; }
  .muted { color: #999; }
  .short { color: #b91c1c; font-weight: bold; }
  .section { font-weight: bold; font-size: 8.8pt; color: #1e3a8a; margin: 9px 0 3px; }
  table.sign { width: 100%; border-collapse: collapse; margin-top: 16px; }
  table.sign td { vertical-align: bottom; padding: 0 10px; font-size: 8pt; text-align: center; }
  .line { border-top: 0.6px solid #000; padding-top: 3px; }
  ul.notes { margin: 7px 0 0 14px; padding: 0; font-size: 7.2pt; color: #333; line-height: 1.35; }
  .doc-note { margin-top: 5px; font-size: 7.6pt; }
</style>
</head>
<body>
<?php foreach ($pages as $pi => $pg):
    $s = $pg['s'];
    $sn = 0; ?>
  <?php if ($pi > 0): ?><!--PDF-CHUNK--><pagebreak /><?php endif; ?>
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
      <td style="text-align:left; width:25%"><?= $serial !== null ? e($serial) : e('CUJ/Exam/Invigilation/' . date('Y', strtotime($issuedOn)) . '/') ?></td>
      <td style="text-align:center; font-weight:bold; font-size:10pt;">INVIGILATOR ATTENDANCE SHEET &middot; <?= pdf_text($examTitle) ?></td>
      <td style="text-align:right; width:25%"><?= e(long_date($issuedOn)) ?></td>
    </tr>
  </table>
  <table class="sess">
    <tr>
      <td style="width:34%"><span class="big"><?= e(ddmmyyyy($s['exam_date'])) ?> (<?= e($s['weekday']) ?>)</span> &nbsp;&middot;&nbsp; <?= e(\App\Services\DutyAttendanceService::sessionName($s)) ?> &middot; <?= e($s['time_slot_label']) ?></td>
      <td style="width:33%"><b><?= $pg['reappear'] ? 'Re-appear Examination' . ($pg['centre'] !== '' && $pg['centre'] !== \App\Services\DutyService::REAPPEAR_PLACE ? ' &middot; Centre: ' . pdf_text($pg['centre']) : '') : ($pg['centre'] !== '' ? 'Centre: ' . pdf_text($pg['centre']) : 'All rooms') ?></b>
        &nbsp;&middot;&nbsp; <?= $pg['reappear'] ? count($s['papers']) . ' paper(s)' : count($pg['rooms']) . ' room(s)' ?> &middot; <?= (int) $pg['students'] ?> students</td>
      <td><?php if ($pg['deputy']): ?>Deputy Superintendent: <b><?= pdf_text($pg['deputy']['name']) ?></b><?php elseif ($superintendent): ?>Superintendent: <b><?= pdf_text($superintendent['name']) ?></b><?php endif; ?></td>
    </tr>
  </table>

  <table class="att">
    <thead>
      <tr>
        <th style="width:3%" rowspan="2">S.No.</th>
        <th style="width:8%" rowspan="2">Room / Class</th>
        <th style="width:20%" rowspan="2">Course / Programme / Sem</th>
        <th style="width:5%" rowspan="2">Students Allotted</th>
        <th class="fill" style="width:10%" colspan="2">Students</th>
        <th style="width:13%" rowspan="2">Invigilator</th>
        <th class="fill" style="width:12%" colspan="2">On Arrival</th>
        <th class="fill" style="width:13%" colspan="3">Answer Books</th>
        <th class="fill" style="width:4%" rowspan="2">UFM Cases</th>
        <th class="fill" style="width:7%" rowspan="2">Signature on Relieving</th>
        <th class="fill" style="width:5%" rowspan="2">Remarks</th>
      </tr>
      <tr>
        <th class="fill" style="width:5%">Present</th>
        <th class="fill" style="width:5%">Absent</th>
        <th class="fill" style="width:4%">Time</th>
        <th class="fill" style="width:8%">Signature</th>
        <th class="fill" style="width:4%">Copies Issued</th>
        <th class="fill" style="width:4%">Suppl. Sheets</th>
        <th class="fill" style="width:5%">Unused Copies Returned</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($pg['rooms'] as $room):
        $people = $room['invigilators'];
        $lines = max(count($people), (int) $room['required'], 1);
        $span = $lines > 1 ? ' rowspan="' . $lines . '"' : '';
        $sn++;
        for ($i = 0; $i < $lines; $i++): ?>
      <tr>
        <?php if ($i === 0): ?>
        <td class="c"<?= $span ?>><?= $sn ?></td>
        <td class="rm"<?= $span ?>><?= $room['room'] !== '' ? pdf_text($room['room']) : '' ?><?php if (($room['floor'] ?? '') !== ''): ?><div class="fl"><?= pdf_text($room['floor']) ?></div><?php endif; ?></td>
        <td class="crs"<?= $span ?>><?= !empty($room['lines']) ? $courses($room['lines']) : ($room['codes'] ? e(implode(', ', $room['codes'])) : '') ?></td>
        <td class="c"<?= $span ?>><?= (int) $room['students'] ?></td>
        <td<?= $span ?>></td><td<?= $span ?>></td>
        <?php endif; ?>
        <td><?= isset($people[$i]) ? $person($people[$i]) : '<span class="short">Not assigned</span>' ?></td>
        <?= $blank ?><?= $blank ?>
        <?php if ($i === 0): ?>
        <td<?= $span ?>></td><td<?= $span ?>></td><td<?= $span ?>></td><td<?= $span ?>></td>
        <?php endif; ?>
        <?= $blank ?>
        <?php if ($i === 0): ?><td<?= $span ?>></td><?php endif; ?>
      </tr>
    <?php endfor; endforeach; ?>
    <?php foreach ($pg['unroomed'] as $a): $sn++; ?>
      <tr>
        <td class="c"><?= $sn ?></td><td class="rm">Room not fixed</td><td></td><td></td><?= $blank ?><?= $blank ?>
        <td><?= $person($a) ?></td><?= str_repeat($blank, 8) ?>
      </tr>
    <?php endforeach; ?>
      <tr class="tot">
        <td colspan="3" style="text-align:right">Total</td>
        <td class="c"><?= (int) $pg['students'] ?></td>
        <td></td><td></td><td colspan="3"></td><td></td><td></td><td></td><td></td><td colspan="2"></td>
      </tr>
    </tbody>
  </table>

  <?php if ($pg['reserves'] || $pg['reserve_required']): ?>
  <div class="section">Reserve Invigilators</div>
  <table class="att">
    <thead>
      <tr>
        <th style="width:3%">S.No.</th>
        <th style="width:22%">Reserve Invigilator</th>
        <th class="fill" style="width:7%">Arrival Time</th>
        <th class="fill" style="width:14%">Signature</th>
        <th class="fill" style="width:16%">Deployed to Room (if called)</th>
        <th class="fill" style="width:8%">Time</th>
        <th class="fill" style="width:14%">Signature on Relieving</th>
        <th class="fill" style="width:16%">Remarks</th>
      </tr>
    </thead>
    <tbody>
    <?php for ($i = 0; $i < max(count($pg['reserves']), (int) $pg['reserve_required']); $i++): ?>
      <tr>
        <td class="c"><?= $i + 1 ?></td>
        <td><?= isset($pg['reserves'][$i]) ? $person($pg['reserves'][$i]) : '<span class="short">Not assigned</span>' ?></td>
        <?= str_repeat($blank, 6) ?>
      </tr>
    <?php endfor; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <ul class="notes">
    <li>Invigilators sign with the time on arrival (at least 30 minutes before the paper) and again when relieved after the answer books are handed over.</li>
    <li>Copies Issued + Unused Copies Returned must equal the answer books received for the room; Present + Absent must equal Students Allotted.</li>
    <li>Record any unfair-means (UFM) case with the roll number in Remarks and report it to the Superintendent at once.</li>
  </ul>

  <table class="sign serif">
    <tr>
      <td style="width:33%; height:36px"></td>
      <td style="width:34%"></td>
      <td style="width:33%"></td>
    </tr>
    <tr>
      <td><div class="line">Prepared / Verified by</div></td>
      <td><div class="line"><?= $pg['deputy'] ? 'Deputy Superintendent (' . pdf_text($pg['centre']) . ')<br />' . pdf_text($pg['deputy']['name'])
          : 'Deputy Superintendent' . ($pg['reappear'] && $pg['centre'] !== '' && $pg['centre'] !== \App\Services\DutyService::REAPPEAR_PLACE ? ' (' . pdf_text($pg['centre']) . ')' : '') ?></div></td>
      <td><div class="line">Superintendent<?= $superintendent ? '<br />' . pdf_text($superintendent['name']) : '' ?></div></td>
    </tr>
  </table>
  <?php if ($note !== null && $note !== ''): ?>
  <div class="doc-note serif"><?= nl2br(pdf_text($note)) ?></div>
  <?php endif; ?>
<?php endforeach; ?>
<?php if (!$pages): ?>
  <p>No sessions in this exam cycle.</p>
<?php endif; ?>
</body>
</html>

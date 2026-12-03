<?php
/** @var string|null $logoDataUri */
/** @var string|null $signatureDataUri */
/** @var string $controllerName */
/** @var string $controllerTitle */
/** @var array $cycle */
/** @var array $person      one DutyService::overview()['staff_load'] row */
/** @var string $issuedOn */
/** @var string|null $serial */
/** @var string|null $note */

$serial = $serial ?? null;
$tag = $tag ?? null;
$note = $note ?? null;
$examName = $cycle['title'] . ' - ' . $cycle['month_year'];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<style>
  body { font-family: "DejaVu Serif", serif; color: #000; font-size: 13px; }
  .hindi { font-family: "lohitdevanagari", sans-serif; }
  table.letterhead { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
  table.letterhead td { padding: 0; }
  .l1 { font-size: 20px; font-weight: bold; }
  .l2 { font-size: 19px; font-weight: bold; }
  .l3, .l4 { font-size: 12px; }
  .rule { border: none; border-top: 1.5px solid #000; margin: 4px 0; }
  table.refrow { width: 100%; border-collapse: collapse; font-size: 13px; margin: 6px 0 10px; }
  table.refrow td { padding: 0; }
  .to-block div { margin: 1px 0; }
  .subject { margin: 12px 0 8px; font-weight: bold; }
  .body-text { text-align: justify; line-height: 1.45; margin-bottom: 8px; }
  table.duties { width: 100%; border-collapse: collapse; margin: 6px 0 14px; }
  table.duties th, table.duties td { border: 1px solid #000; padding: 4px 5px; font-size: 12px; text-align: center; }
  table.duties th { background: #e5e7eb; }
  table.duties tr.duty-course td { text-align: left; font-size: 11.5px; padding: 3px 6px 4px; background: #f8fafc; }
  table.duties tr.duty-course td.lbl { font-weight: bold; background: #eef2f7; font-size: 10.5px; text-align: center; }
  table.duties tr.duty-course td.codes { text-align: center; }
  table.duties tr.duty-course .pgc { margin-top: 3px; font-size: 10.5px; color: #333; }
  table.duties tr { page-break-inside: avoid; }
  .muted { color: #555; font-style: italic; }
  ol.instructions { margin: 4px 0 0 18px; padding: 0; font-size: 12px; line-height: 1.5; }
  table.footer { width: 100%; border-collapse: collapse; margin-top: 22px; }
  table.footer td { vertical-align: top; padding: 0; font-size: 13px; }
  .sign-block { text-align: center; }
  .sign-block img { height: 50px; }
  .doc-note { margin-top: 16px; font-size: 12px; }
</style>
</head>
<body>
  <table class="letterhead">
    <tr>
      <td style="width:20%; text-align:left; vertical-align:middle;"><?php if ($logoDataUri): ?><img src="<?= e($logoDataUri) ?>" style="height:70px" /><?php endif; ?></td>
      <td style="width:60%; text-align:center; vertical-align:middle;">
        <div class="l1 hindi">जम्मू केंद्रीय विश्वविद्यालय</div>
        <div class="l2">Central University of Jammu</div>
        <div class="l3 hindi">राया-सूचानी (बागला)-181143, सांबा, जम्मू (जम्मू और कश्मीर)</div>
        <div class="l4">Rahya-Suchani (Bagla), Samba-181143, Jammu</div>
      </td>
      <td style="width:20%;"></td>
    </tr>
  </table>
  <hr class="rule" />
  <table class="refrow">
    <tr>
      <td style="text-align:left"><?= $serial !== null ? e($serial) : e('CUJ/Exam/Invigilation/' . date('Y', strtotime($issuedOn)) . '/') ?></td>
      <td style="text-align:right"><?= e(long_date($issuedOn)) ?></td>
    </tr>
  </table>
  <?php if ($tag !== null && $tag !== ''): ?>
  <div style="text-align:center; font-weight:bold; font-size:13px; margin:4px 0 2px;">(<?= pdf_text($tag) ?>)</div>
  <?php endif; ?>

  <div class="to-block">
    <div>To</div>
    <div style="font-weight:bold"><?= pdf_text($person['name']) ?> (<?= e($person['employee_code']) ?>)</div>
    <?php if (!empty($person['designation'])): ?><div><?= pdf_text($person['designation']) ?></div><?php endif; ?>
    <?php if (!empty($person['department_name'])): ?><div><?= pdf_text($person['department_name']) ?></div><?php endif; ?>
    <div>Central University of Jammu</div>
  </div>

<?php
  // Whole-exam role: Superintendent (all sessions) or Deputy Superintendent of one centre.
  $wholeRole = !empty($person['is_superintendent']) ? 'Superintendent' : (!empty($person['deputy_centre']) ? 'Deputy Superintendent' : null);
  $wholeSessions = !empty($person['is_superintendent']) ? ($person['superintendent_sessions'] ?? []) : ($person['deputy_sessions'] ?? []);
  $wholeDates = array_values(array_unique(array_column($wholeSessions, 'exam_date')));
?>
  <?php if ($wholeRole !== null): ?>
  <div class="subject">Subject: Appointment as <?= e($wholeRole) ?> for the <?= pdf_text($examName) ?></div>

  <div class="body-text">
    Sir/Madam,<br />
    You are hereby appointed as <b><?= e($wholeRole) ?></b><?php if ($wholeRole === 'Deputy Superintendent'): ?> of
    <b>Centre <?= pdf_text($person['deputy_centre']) ?></b><?php endif; ?> for the <?= pdf_text($examName) ?>,
    <?= $wholeDates ? 'from <b>' . e(ddmmyyyy($wholeDates[0])) . '</b> to <b>' . e(ddmmyyyy($wholeDates[count($wholeDates) - 1])) . '</b>, ' : '' ?>for all the
    sessions listed below. You will not be assigned any invigilation or reserve duty during the examination.
    You are requested to report at least 45 minutes before the start of each session.
  </div>

  <table class="duties">
    <thead>
      <tr><th style="width:10%">S.No.</th><th style="width:22%">Date</th><th style="width:20%">Day</th><th style="width:24%">Time</th><th style="width:24%"><?= $wholeRole === 'Superintendent' ? 'Duty' : 'Centre' ?></th></tr>
    </thead>
    <tbody>
      <?php foreach ($wholeSessions as $i => $ws): ?>
      <tr>
        <td><?= $i + 1 ?></td>
        <td><?= e(ddmmyyyy($ws['exam_date'])) ?></td>
        <td><?= e($ws['weekday']) ?></td>
        <td><?= e($ws['time_slot_label']) ?></td>
        <td><?= $wholeRole === 'Superintendent' ? 'Superintendent' : pdf_text($person['deputy_centre']) . (!empty($ws['reappear']) ? ' (Re-appear)' : (isset($ws['rooms']) ? ' (' . (int) $ws['rooms'] . ' rooms)' : '')) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$wholeSessions): ?>
      <tr><td colspan="5" class="muted">All sessions of the examination (seating not uploaded yet)</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <?php if ($person['duties']): ?>
  <?php if ($wholeRole === null): ?>
  <div class="subject">Subject: Invigilation duty for the <?= pdf_text($examName) ?></div>

  <div class="body-text">
    Sir/Madam,<br />
    You have been assigned invigilation duty for the <?= pdf_text($examName) ?> on the dates and sessions
    listed below. You are requested to report at the examination centre at least 30 minutes before the
    start of each session.
  </div>
  <?php endif; ?>

  <table class="duties">
    <thead>
      <tr><th style="width:8%">S.No.</th><th style="width:16%">Date</th><th style="width:15%">Day</th><th style="width:21%">Time</th><th style="width:22%">Room / Class</th><th style="width:18%">Duty</th></tr>
    </thead>
    <tbody>
      <?php foreach ($person['duties'] as $i => $d): ?>
      <tr>
        <td rowspan="2"><?= $i + 1 ?></td>
        <td><?= e(ddmmyyyy($d['exam_date'])) ?></td>
        <td><?= e($d['weekday']) ?></td>
        <td><?= e($d['time_slot_label']) ?></td>
        <td><?= \App\Services\DutyService::dutyPlace($d) !== null ? pdf_text(\App\Services\DutyService::dutyPlace($d)) : '&ndash;' ?></td>
        <td><?= e(\App\Services\DutyService::roleLabel($d['role'])) ?></td>
      </tr>
      <tr class="duty-course">
        <td class="lbl">Course Code<br />&amp; Name</td>
        <td colspan="2" class="codes"><?= !empty($d['courses']) ? implode('<br />', array_map(static fn ($c) => '<b>' . e($c['code']) . '</b>', $d['courses'])) : '<span class="muted">&ndash;</span>' ?></td>
        <td colspan="2">
          <?php if (!empty($d['courses'])): ?>
            <?= implode('<br />', array_map(static fn ($c) => pdf_text($c['name']), $d['courses'])) ?>
            <?php $pc = \App\Services\DutyService::programCounts($d['room_programs'] ?? []); if ($pc): ?>
            <div class="pgc"><b>Students:</b> <?= implode('; ', array_map('pdf_text', $pc)) ?><?php if ($d['room_students'] !== null): ?> &middot; <b>Total: <?= (int) $d['room_students'] ?></b><?php endif; ?></div>
            <?php endif; ?>
          <?php elseif ($d['role'] === 'RESERVE'): ?>
            Reserve
          <?php else: ?>
            <span class="muted">As per the seating plan of the room</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <div style="font-weight:bold">Instructions</div>
  <ol class="instructions">
    <?php if ($wholeRole === 'Superintendent'): ?>
    <li>The Superintendent is responsible for the conduct of the whole examination at all centres.</li>
    <?php elseif ($wholeRole === 'Deputy Superintendent'): ?>
    <li>The Deputy Superintendent supervises all rooms, invigilators and reserves of the centre in every session.</li>
    <?php else: ?>
    <li>Duties can be exchanged only with the prior approval of the Examination Branch.</li>
    <li>Reserve invigilators must report at the scheduled time and remain available for the whole session.</li>
    <?php endif; ?>
    <li>If you cannot perform a duty, inform the Examination Branch in writing well in advance.</li>
  </ol>

  <table class="footer">
    <tr>
      <td style="width:50%;"></td>
      <td class="sign-block" style="width:50%;">
        <?php if ($signatureDataUri): ?><img src="<?= e($signatureDataUri) ?>" /><?php endif; ?>
        <?php if ($controllerName): ?><div style="font-weight:bold"><?= nl2br(pdf_text($controllerName)) ?></div><?php endif; ?>
        <div style="font-weight:bold"><?= e($controllerTitle) ?></div>
      </td>
    </tr>
  </table>
  <?php if ($note !== null && $note !== ''): ?>
  <div class="doc-note"><?= nl2br(pdf_text($note)) ?></div>
  <?php endif; ?>
</body>
</html>

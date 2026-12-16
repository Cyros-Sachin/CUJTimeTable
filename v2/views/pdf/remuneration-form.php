<?php
/** @var string|null $logoDataUri */
/** @var array $form   one DutyRemunerationService::form() */

use App\Services\DutyService;

$person = $form['person'];
$fields = [
    'Name of the Invigilator' => $person['name'],
    'Designation' => $person['designation'],
    'Department' => $person['department_name'],
    'Employee Code' => $person['employee_code'],
    'PAN Card No' => '', // always filled in by hand
];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<style>
  body { font-family: "DejaVu Sans Condensed", sans-serif; color: #000; font-size: 12.5px; }
  .hindi { font-family: "lohitdevanagari", sans-serif; }
  table.letterhead { width: 100%; border-collapse: collapse; }
  table.letterhead td { padding: 0; vertical-align: middle; }
  .l1 { font-size: 27px; font-weight: bold; }
  .l2 { font-size: 18px; font-weight: bold; }
  .l3, .l4 { font-size: 12px; font-weight: bold; }
  .title { text-align: center; font-size: 15px; font-weight: bold; text-decoration: underline; margin: 30px 0 22px; }
  table.fields { width: 100%; border-collapse: collapse; }
  table.fields td { padding: 11px 0 2px; vertical-align: bottom; }
  table.fields td.val { border-bottom: 1px solid #000; padding-left: 6px; font-weight: bold; }
  .heading { text-align: center; font-weight: bold; font-size: 13.5px; margin: 30px 0 10px; }
  table.duties { width: 100%; border-collapse: collapse; }
  table.duties th, table.duties td { border: 1px solid #000; padding: 5px 6px; text-align: center; }
  table.duties tr { page-break-inside: avoid; }
  .closing { page-break-inside: avoid; }
  .closing .sum { margin-top: 14px; }
  table.sign { width: 100%; border-collapse: collapse; margin-top: 70px; }
  table.sign td { padding: 0; }
</style>
</head>
<body>
  <table class="letterhead">
    <tr>
      <td style="width:17%; text-align:left;"><?php if ($logoDataUri): ?><img src="<?= e($logoDataUri) ?>" style="height:80px" /><?php endif; ?></td>
      <td style="width:75%; text-align:center;">
        <div class="l1 hindi">जम्मू केंद्रीय विश्वविद्यालय</div>
        <div class="l2">CENTRAL UNIVERSITY OF JAMMU</div>
        <div class="l3 hindi">राया-सुचानी (बागला), जिला सांबा-181143, जम्मू (जम्मू एवं कश्मीर)</div>
        <div class="l4">Rahya-Suchani (Bagla), District Samba-181143, Jammu (Jammu &amp; Kashmir)</div>
      </td>
      <td style="width:8%;"></td>
    </tr>
  </table>

  <div class="title">PROFORMA FOR INVIGILATION DUTIES</div>

  <?php foreach ($fields as $label => $value): ?>
  <table class="fields"><tr>
    <td style="width:<?= $label === 'Name of the Invigilator' ? 26 : 17 ?>%"><?= e($label) ?>:</td>
    <td class="val"><?= trim((string) $value) !== '' ? pdf_text($value) : '&nbsp;' ?></td>
  </tr></table>
  <?php endforeach; ?>

  <div class="heading">DETAILS OF THE DUTIES PERFORMED</div>
  <table class="duties">
    <thead>
      <tr><th style="width:9%">S. No.</th><th style="width:45%">Place of Duty</th><th style="width:20%">Date</th><th style="width:26%">Time Slot</th></tr>
    </thead>
    <tbody>
      <?php foreach ($form['duties'] as $i => $d): $place = DutyService::dutyPlace($d); ?>
      <tr>
        <td><?= $i + 1 ?>.</td>
        <td><?= $place !== null ? pdf_text($place) : '&nbsp;' ?><?= $d['role'] === 'RESERVE' ? ' (Reserve)' : '' ?></td>
        <td><?= e(ddmmyyyy($d['exam_date'])) ?></td>
        <td><?= e($d['time_slot_label']) ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>

  <div class="closing">
    <div class="sum" style="margin-top:24px">Total No. of Duties Performed: <b><?= (int) $form['count'] ?></b></div>
    <div class="sum">Total amount claimed (Rs. <?= (int) $form['rate'] ?>/- per duty): <b>Rs. <?= number_format((int) $form['amount']) ?>/-</b></div>
    <table class="sign"><tr>
      <td style="text-align:left">Signature of the Invigilator</td>
      <td style="text-align:right">Signature of the Superintendent</td>
    </tr></table>
  </div>
</body>
</html>

<?php
/** @var string|null $logoDataUri */
/** @var string|null $signatureDataUri */
/** @var string $controllerName */
/** @var string $controllerTitle */
/** @var string $issuedOn */
/** @var string $cycleTitle */
/** @var string $cycleMonthYear */
/** @var string|null $departmentName  null for the date-wise sheet */
/** @var string|null $programName     null for the date-wise sheet */
/** @var int|null $semester */
/** @var string|null $title           overrides the default heading */
/** @var string $examType */
/** @var array $rows */
/** @var array|null $groups          date-wise sheet: [{departmentName, semesters: [{programName, semester, rows[]}]}] */
/** @var string|null $serial         admin-only serial number appended to the ref line */
/** @var string|null $note           admin-only note printed at the end of the document */
/** @var string|null $tag            admin-only word printed below the heading, e.g. "Revised" */

$groups = $groups ?? null;
$serial = $serial ?? null;
$note = $note ?? null;
$tag = $tag ?? null;
$title = $title ?? ('DATE SHEET FOR ' . mb_strtoupper($cycleTitle) . ' - ' . $cycleMonthYear);
$reappearSuffix = $examType === 'REAPPEAR' ? ' (REAPPEAR)' : '';
$programLine = $programName
    ? pdf_text($programName) . ($semester ? ' SEMESTER-' . to_roman((int) $semester) : '') . $reappearSuffix
    : ($examType === 'REAPPEAR' ? '(REAPPEAR)' : '');
// Department sub-headings only when the date-wise sheet spans more than the department in the heading.
$showDeptHeadings = $groups && !$departmentName;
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
  table.refrow { width: 100%; border-collapse: collapse; font-size: 13px; margin: 6px 0; }
  table.refrow td { padding: 0; }
  .title { text-align: center; font-weight: bold; text-decoration: underline; font-size: 13px; margin: 10px 0 4px; }
  .dept-line { text-align: center; font-weight: bold; text-decoration: underline; text-transform: uppercase; font-size: 17px; margin: 4px 0 2px; }
  .program-line { text-align: center; font-weight: bold; text-decoration: underline; font-size: 16px; margin: 2px 0 12px; }
  .tag-line { text-align: center; font-weight: bold; font-size: 15px; margin: 0 0 10px; }
  table.datesheet { width: 100%; border-collapse: collapse; margin-top: 8px; }
  table.datesheet th, table.datesheet td { border: 1px solid #000; padding: 6px 8px; font-size: 13px; }
  table.datesheet th { text-align: center; font-weight: bold; }
  table.datesheet tr { page-break-inside: avoid; }
  td.date-cell { text-align: center; white-space: nowrap; }
  td.date-cell .weekday { font-size: 11px; }
  td.code-cell { text-align: center; white-space: nowrap; }
  td.name-cell { text-align: center; }
  tr.dept-head td { font-weight: bold; text-transform: uppercase; background: #d9d9d9; text-align: center; font-size: 13px; }
  tr.sem-head td { font-weight: bold; background: #f0f0f0; text-align: left; font-size: 12px; }
  td.time-cell { text-align: center; white-space: nowrap; }
  table.footer { width: 100%; border-collapse: collapse; margin-top: 46px; }
  table.footer td { vertical-align: top; padding: 0; font-size: 13px; }
  .to-block .head-line { font-weight: bold; }
  .sign-block { text-align: center; }
  .sign-block img { height: 50px; }
  .sign-block .controller-name { font-weight: bold; }
  .sign-block .controller-title { font-weight: bold; margin-top: 2px; }
  table.datesheet tr.group-gap td { border: none; padding: 0; height: 18px; }
  .doc-note { margin-top: 18px; font-size: 12px; }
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
      <td style="text-align:left"><?= $serial !== null ? e($serial) : e("CUJ/Exam/Datesheet/" . date("Y", strtotime($issuedOn)) . "/") ?></td>
      <td style="text-align:right"><?= e(long_date($issuedOn)) ?></td>
    </tr>
  </table>
  <div class="title"><?= pdf_text($title) ?></div>
  <?php if ($departmentName): ?><div class="dept-line"><?= pdf_text(mb_strtoupper($departmentName)) ?></div><?php endif; ?>
  <?php if ($programLine): ?><div class="program-line"><?= $programLine ?></div><?php endif; ?>
  <?php if ($tag !== null && $tag !== ''): ?><div class="tag-line">(<?= pdf_text($tag) ?>)</div><?php endif; ?>

  <table class="datesheet">
    <thead>
      <tr>
        <th style="width:17%">Date</th>
        <th style="width:23%">Course Code</th>
        <th style="width:36%">Courses Name</th>
        <th style="width:24%">Time</th>
      </tr>
    </thead>
    <tbody>
      <?php
      $renderRow = static function (array $row): void { ?>
      <tr>
        <td class="date-cell"><?= e(ddmmyyyy($row['exam_date'])) ?><br /><span class="weekday">(<?= e(weekday_of($row['exam_date'])) ?>)</span></td>
        <td class="code-cell">(<?= e($row['course_code']) ?>)</td>
        <td class="name-cell"><?= pdf_text($row['course_name']) ?></td>
        <td class="time-cell"><?= e($row['time_slot_label']) ?></td>
      </tr>
      <?php };
      ?>
      <?php if ($groups): ?>
        <?php $groupIndex = 0; ?>
        <?php foreach ($groups as $group): ?>
          <?php if ($showDeptHeadings): ?>
          <?php if ($groupIndex > 0): ?><tr class="group-gap"><td colspan="4">&nbsp;</td></tr><?php endif; ?>
          <tr class="dept-head"><td colspan="4"><?= pdf_text(mb_strtoupper($group['departmentName'])) ?></td></tr>
          <?php endif; ?>
          <?php foreach ($group['semesters'] as $semIndex => $sem): ?>
          <?php if ($groupIndex > 0 && !($showDeptHeadings && $semIndex === 0)): ?>
          <tr class="group-gap"><td colspan="4">&nbsp;</td></tr>
          <?php endif; ?>
          <?php $groupIndex++; ?>
          <tr class="sem-head">
            <td colspan="4"><?= pdf_text($sem['programName']) ?><?php if (!empty($sem['semester'])): ?> &mdash; Semester-<?= e(to_roman((int) $sem['semester'])) ?><?php endif; ?></td>
          </tr>
            <?php foreach ($sem['rows'] as $row) { $renderRow($row); } ?>
          <?php endforeach; ?>
        <?php endforeach; ?>
      <?php else: ?>
        <?php foreach ($rows as $row) { $renderRow($row); } ?>
      <?php endif; ?>
    </tbody>
  </table>

  <table class="footer">
    <tr>
      <td class="to-block" style="width:50%; padding-top:35mm;">
        <?php if ($departmentName): ?>
        <div>To</div>
        <div class="head-line">The Head,</div>
        <div><?= pdf_text($departmentName) ?></div>
        <?php endif; ?>
      </td>
      <td class="sign-block" style="width:50%; padding-top:10mm;">
        <?php if ($signatureDataUri): ?><img src="<?= e($signatureDataUri) ?>" /><?php endif; ?>
        <?php if ($controllerName): ?><div class="controller-name"><?= nl2br(pdf_text($controllerName)) ?></div><?php endif; ?>
        <div class="controller-title"><?= e($controllerTitle) ?></div>
      </td>
    </tr>
  </table>
  <?php if ($note !== null && $note !== ''): ?>
  <div class="doc-note">
    <?= nl2br(pdf_text($note)) ?>
  </div>
  <?php endif; ?>
</body>
</html>

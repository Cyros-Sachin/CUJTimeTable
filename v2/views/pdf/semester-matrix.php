<?php
/** @var string|null $logoDataUri */
/** @var string $cycleTitle */
/** @var string $cycleMonthYear */
/** @var int[] $semesters   the semester columns */
/** @var array $rows        each: department_name, program_name, sems => [sem => 'Y'|'R'] */
/** @var string|null $part  'odd' / 'even' (alternate rows of the full list) or null for all */
/** @var string|null $issuedOn */
/** @var string|null $serial */
/** @var string|null $note */
/** @var string|null $tag */

$issuedOn = $issuedOn ?? date('Y-m-d');
$title = 'PROGRAMMES AND SEMESTERS WITH PAPERS - ' . mb_strtoupper($cycleTitle) . ' - ' . $cycleMonthYear;
$partLabel = $part === 'odd' ? 'List 1' : ($part === 'even' ? 'List 2' : null);
$hasReappearOnly = false;
foreach ($rows as $row) {
    if (in_array('R', $row['sems'], true)) {
        $hasReappearOnly = true;
        break;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<style>
  body { font-family: "DejaVu Serif", serif; color: #000; font-size: 11px; }
  .hindi { font-family: "lohitdevanagari", sans-serif; }
  table.letterhead { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
  table.letterhead td { padding: 0; }
  .l1 { font-size: 18px; font-weight: bold; }
  .l2 { font-size: 17px; font-weight: bold; }
  .l3, .l4 { font-size: 11px; }
  .rule { border: none; border-top: 1.5px solid #000; margin: 4px 0; }
  table.refrow { width: 100%; border-collapse: collapse; font-size: 11px; margin: 4px 0; }
  table.refrow td { padding: 0; }
  .title { text-align: center; font-weight: bold; text-decoration: underline; font-size: 14px; margin: 8px 0 6px; }
  .sub { text-align: center; font-weight: bold; font-size: 12px; margin: 0 0 8px; }
  table.matrix { width: 100%; border-collapse: collapse; }
  table.matrix th, table.matrix td { border: 1px solid #000; padding: 4px 6px; font-size: 11px; }
  table.matrix th { text-align: center; font-weight: bold; }
  table.matrix tr { page-break-inside: avoid; }
  td.center { text-align: center; }
  td.mark { text-align: center; font-family: "DejaVu Sans", sans-serif; font-size: 12px; }
  .yes { color: #0a7a2f; }
  .no { color: #c0392b; }
  .re { color: #b26b00; }
  .legend { margin-top: 8px; font-size: 10px; }
  .legend span.sym { font-family: "DejaVu Sans", sans-serif; }
  .doc-note { margin-top: 14px; font-size: 11px; }
</style>
</head>
<body>
  <table class="letterhead">
    <tr>
      <td style="width:15%; text-align:left; vertical-align:middle;"><?php if ($logoDataUri): ?><img src="<?= e($logoDataUri) ?>" style="height:70px" /><?php endif; ?></td>
      <td style="width:70%; text-align:center; vertical-align:middle;">
        <div class="l1 hindi">जम्मू केंद्रीय विश्वविद्यालय</div>
        <div class="l2">Central University of Jammu</div>
        <div class="l3 hindi">राया-सूचानी (बागला)-181143, सांबा, जम्मू (जम्मू और कश्मीर)</div>
        <div class="l4">Rahya-Suchani (Bagla), Samba-181143, Jammu</div>
      </td>
      <td style="width:15%;"></td>
    </tr>
  </table>
  <hr class="rule" />
  <table class="refrow">
    <tr>
      <td style="text-align:left"><?= $serial !== null ? e($serial) : '' ?></td>
      <td style="text-align:right"><?= e(long_date($issuedOn)) ?></td>
    </tr>
  </table>
  <div class="title"><?= pdf_text($title) ?></div>
  <?php if ($partLabel !== null): ?><div class="sub"><?= e($partLabel) ?></div><?php endif; ?>
  <?php if ($tag !== null && $tag !== ''): ?><div class="sub">(<?= pdf_text($tag) ?>)</div><?php endif; ?>

  <table class="matrix">
    <thead>
      <tr>
        <th style="width:6%">Sr. No.</th><th>Programme Name</th><th>Department</th>
        <?php foreach ($semesters as $s): ?><th style="width:6%">Sem <?= (int) $s ?></th><?php endforeach; ?>
      </tr>
    </thead>
    <tbody>
      <?php foreach (array_values($rows) as $i => $row): ?>
      <tr>
        <td class="center"><?= $i + 1 ?></td>
        <td><?= pdf_text($row['program_name']) ?></td>
        <td><?= pdf_text($row['department_name']) ?></td>
        <?php foreach ($semesters as $s): $m = $row['sems'][$s] ?? null; ?>
          <?php if ($m === 'Y'): ?><td class="mark yes">&#10004;</td>
          <?php elseif ($m === 'R'): ?><td class="mark re">&#10004;<sup>R</sup></td>
          <?php else: ?><td class="mark no">&#10008;</td><?php endif; ?>
        <?php endforeach; ?>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <div class="legend">
    <span class="sym yes">&#10004;</span> = has paper(s) in this semester
    <?php if ($hasReappearOnly): ?>&nbsp;&nbsp; <span class="sym re">&#10004;<sup>R</sup></span> = re-appear papers only<?php endif; ?>
    &nbsp;&nbsp; <span class="sym no">&#10008;</span> = no paper
  </div>
  <?php if ($note !== null && $note !== ''): ?>
  <div class="doc-note"><?= nl2br(pdf_text($note)) ?></div>
  <?php endif; ?>
</body>
</html>

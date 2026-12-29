<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\View;
use Mpdf\Mpdf;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;

class PdfService
{
    private static string $root = __DIR__ . '/../..';

    private static function settings(): array
    {
        $rows = Db::conn()->query('SELECT k, v FROM settings')->fetchAll();
        $map = [];
        foreach ($rows as $row) {
            $map[$row['k']] = $row['v'];
        }
        return [
            'controllerTitle' => $map['controller_title'] ?? 'Controller of Examinations',
            'controllerName' => $map['controller_name'] ?? '',
            'logoPath' => $map['logo_path'] ?? '',
            'signaturePath' => $map['signature_path'] ?? '',
        ];
    }

    private static function fileToDataUri(?string $relativePath): ?string
    {
        if (!$relativePath) {
            return null;
        }
        $fullPath = self::$root . '/storage/branding/' . basename($relativePath);
        if (!is_file($fullPath)) {
            return null;
        }
        $ext = strtolower((string) pathinfo($fullPath, PATHINFO_EXTENSION));
        $mime = $ext === 'png' ? 'image/png' : 'image/jpeg';
        return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($fullPath));
    }

    /** @param array<string,int> $margins optional overrides, e.g. ['margin_left' => 8] */
    /** Marker a template can put between pages so writeChunked() feeds mPDF one page at a time. */
    private const CHUNK = '<!--PDF-CHUNK-->';

    /**
     * Write long HTML in pieces: mPDF rejects one WriteHTML() call larger than pcre.backtrack_limit
     * (1 MB by default). The <style> in the first piece stays in force for the rest.
     */
    private static function writeChunked(Mpdf $mpdf, string $html): void
    {
        foreach (explode(self::CHUNK, $html) as $chunk) {
            if (trim($chunk) !== '') {
                $mpdf->WriteHTML($chunk);
            }
        }
    }

    private static function newMpdf(string $format, array $margins = []): Mpdf
    {
        // Large rosters make large HTML; give mPDF's regexes room (default is 1,000,000).
        if ((int) ini_get('pcre.backtrack_limit') < 10000000) {
            ini_set('pcre.backtrack_limit', '10000000');
        }
        $defaults = (new ConfigVariables())->getDefaults();
        $fontDirs = $defaults['fontDir'];
        $fontDefaults = (new FontVariables())->getDefaults();
        $fontData = $fontDefaults['fontdata'];

        return new Mpdf($margins + [
            'mode' => 'utf-8',
            'format' => $format,
            'margin_left' => 18,
            'margin_right' => 18,
            'margin_top' => 16,
            'margin_bottom' => 16,
            'tempDir' => self::$root . '/storage/tmp',
            'fontDir' => array_merge($fontDirs, [self::$root . '/resources/fonts']),
            // Lohit Devanagari, not Noto — see the Dockerfile comment above the
            // font install step for why: this exact mPDF version cannot parse
            // Noto Sans Devanagari's OpenType tables without erroring out.
            'fontdata' => $fontData + [
                'lohitdevanagari' => [
                    'R' => 'LohitDevanagari-Regular.ttf',
                    'useOTL' => 0xFF,
                ],
            ],
            'default_font' => 'dejavuserif',
        ]);
    }

    /**
     * @param array[] $paramsList each as accepted by renderDatesheetPdf(); one datesheet per page group.
     * @param array{serial?: ?string, note?: ?string} $extras serial goes on every datesheet's ref row;
     *        the note is printed on every datesheet, below its "To, The Head" block.
     */
    public static function renderCombinedDatesheetPdf(array $paramsList, array $extras = []): string
    {
        $settings = self::settings();
        $mpdf = self::newMpdf('A4');
        $paramsList = array_values($paramsList);
        $note = $extras['note'] ?? null;
        foreach ($paramsList as $params) {
            if ($note === null && !empty($params['note'])) {
                $note = $params['note'];
            }
        }
        foreach ($paramsList as $i => $params) {
            if ($i > 0) {
                $mpdf->AddPage();
            }
            $params['serial'] = $params['serial'] ?? ($extras['serial'] ?? null);
            $params['tag'] = $params['tag'] ?? ($extras['tag'] ?? null);
            $params['note'] = $note;
            $mpdf->WriteHTML(self::datesheetHtml($params, $settings));
        }
        return $mpdf->Output('', 'S');
    }

    public static function renderDatesheetPdf(array $params): string
    {
        $mpdf = self::newMpdf('A4');
        $mpdf->WriteHTML(self::datesheetHtml($params, self::settings()));
        return $mpdf->Output('', 'S');
    }

    private static function datesheetHtml(array $params, array $settings): string
    {
        return View::renderPartial('pdf/datesheet', [
            'logoDataUri' => self::fileToDataUri($settings['logoPath']),
            'signatureDataUri' => self::fileToDataUri($settings['signaturePath']),
            'controllerName' => $settings['controllerName'],
            'controllerTitle' => $settings['controllerTitle'],
            'issuedOn' => $params['issuedOn'],
            'cycleTitle' => $params['cycleTitle'],
            'cycleMonthYear' => $params['cycleMonthYear'],
            'departmentName' => $params['departmentName'],
            'programName' => $params['programName'],
            'semester' => $params['semester'],
            'examType' => $params['examType'],
            'rows' => $params['rows'],
            'title' => $params['title'] ?? null,
            'groups' => $params['groups'] ?? null,
            'serial' => $params['serial'] ?? null,
            'note' => $params['note'] ?? null,
            'tag' => $params['tag'] ?? null,
        ]);
    }

    /** Shared letterhead/signature data for the duty PDFs. */
    private static function brandingParams(): array
    {
        $settings = self::settings();
        return [
            'logoDataUri' => self::fileToDataUri($settings['logoPath']),
            'signatureDataUri' => self::fileToDataUri($settings['signaturePath']),
            'controllerName' => $settings['controllerName'],
            'controllerTitle' => $settings['controllerTitle'],
        ];
    }

    /** A DRAFT roster is watermarked so an unpublished chart is never mistaken for the final one. */
    private static function draftWatermark(Mpdf $mpdf, array $roster): void
    {
        if ($roster['status'] !== 'PUBLISHED') {
            $mpdf->SetWatermarkText('DRAFT', 0.08);
            $mpdf->showWatermarkText = true;
        }
    }

    /** Date x slot invigilation duty chart (landscape). */
    public static function renderDutyChartPdf(array $overview, array $extras = []): string
    {
        $html = View::renderPartial('pdf/duty-chart', self::brandingParams() + [
            'cycle' => $overview['cycle'],
            'slots' => $overview['slots'],
            'superintendent' => $overview['superintendent'] ?? null,
            'centreDeputies' => $overview['centre_deputies'] ?? [],
            'reappear' => $overview['reappear'] ?? [],
            'issuedOn' => $extras['issued_on'] ?? date('Y-m-d'),
            'serial' => $extras['serial'] ?? null,
            'note' => $extras['note'] ?? null,
        ]);
        $mpdf = self::newMpdf('A4-L', ['margin_left' => 8, 'margin_right' => 8, 'margin_top' => 8, 'margin_bottom' => 10, 'margin_footer' => 4]);
        self::draftWatermark($mpdf, $overview['roster']);
        $mpdf->SetHTMLFooter('<div style="text-align:center;font-size:7.5pt;">Invigilation Duty Chart &middot; ' . e($overview['cycle']['title'] . ' - ' . $overview['cycle']['month_year']) . ' &middot; Page {PAGENO} of {nbpg}</div>');
        $mpdf->WriteHTML($html);
        return $mpdf->Output('', 'S');
    }

    /** Invigilator attendance sheets: one page per centre per session, plus one per re-appear session. */
    public static function renderDutyAttendancePdf(array $overview, array $extras = [], array $filter = []): string
    {
        $html = View::renderPartial('pdf/duty-attendance', self::brandingParams() + [
            'cycle' => $overview['cycle'],
            'pages' => DutyAttendanceService::pages($overview, $filter),
            'superintendent' => $overview['superintendent'] ?? null,
            'issuedOn' => $extras['issued_on'] ?? date('Y-m-d'),
            'serial' => $extras['serial'] ?? null,
            'note' => $extras['note'] ?? null,
        ]);
        $mpdf = self::newMpdf('A4-L', ['margin_left' => 7, 'margin_right' => 7, 'margin_top' => 7, 'margin_bottom' => 10, 'margin_footer' => 4]);
        self::draftWatermark($mpdf, $overview['roster']);
        $mpdf->SetHTMLFooter('<div style="text-align:center;font-size:7.5pt;">Invigilator Attendance Sheet &middot; ' . e($overview['cycle']['title'] . ' - ' . $overview['cycle']['month_year']) . ' &middot; Page {PAGENO} of {nbpg}</div>');
        self::writeChunked($mpdf, $html);
        return $mpdf->Output('', 'S');
    }

    /** Seating notices for the room doors: one landscape page per room and seating (SeatPlanService::notices()). */
    public static function renderSeatNoticePdf(array $cycle, array $notices, array $extras = []): string
    {
        $mpdf = self::newMpdf('A4-L', ['margin_left' => 12, 'margin_right' => 12, 'margin_top' => 10, 'margin_bottom' => 8]);
        foreach ($notices as $page) {
            $mpdf->AddPage('L');
            $mpdf->WriteHTML(View::renderPartial('pdf/seat-notice', ['cycle' => $cycle, 'page' => $page, 'note' => $extras['note'] ?? null]));
        }
        return $mpdf->Output('', 'S');
    }

    /**
     * Roll-wise seating plans: one page per room per session (SeatPlanService::pages()). Rooms with
     * more than 9 seat columns are printed landscape.
     */
    public static function renderSeatPlanPdf(array $cycle, array $pages, array $extras = []): string
    {
        $mpdf = self::newMpdf('A4', ['margin_left' => 8, 'margin_right' => 8, 'margin_top' => 8, 'margin_bottom' => 10, 'margin_footer' => 4]);
        $mpdf->SetHTMLFooter('<div style="text-align:center;font-size:7.5pt;">Seating Plan &middot; ' . e($cycle['title'] . ' - ' . $cycle['month_year']) . ' &middot; Page {PAGENO} of {nbpg}</div>');
        $branding = self::brandingParams();
        foreach ($pages as $page) {
            $mpdf->AddPage($page['columns'] > 9 ? 'L' : 'P');
            $mpdf->WriteHTML(View::renderPartial('pdf/seat-plan', $branding + [
                'cycle' => $cycle,
                'page' => $page,
                'issuedOn' => $extras['issued_on'] ?? date('Y-m-d'),
                'serial' => $extras['serial'] ?? null,
                'note' => $extras['note'] ?? null,
            ]));
        }
        return $mpdf->Output('', 'S');
    }

    /** Date-wise counts per centre: one section for the Superintendent (all centres) and / or one per Deputy (own centre). */
    public static function renderCentreSummaryPdf(array $overview, array $sections, ?string $dateLabel, array $extras = []): string
    {
        $html = View::renderPartial('pdf/centre-summary', self::brandingParams() + [
            'cycle' => $overview['cycle'],
            'sections' => $sections,
            'superintendent' => $overview['superintendent'] ?? null,
            'dateLabel' => $dateLabel,
            'issuedOn' => $extras['issued_on'] ?? date('Y-m-d'),
            'serial' => $extras['serial'] ?? null,
            'note' => $extras['note'] ?? null,
            'tag' => $extras['tag'] ?? null,
        ]);
        $mpdf = self::newMpdf('A4', ['margin_left' => 10, 'margin_right' => 10, 'margin_top' => 10, 'margin_bottom' => 12, 'margin_footer' => 5]);
        self::draftWatermark($mpdf, $overview['roster']);
        $mpdf->SetHTMLFooter('<div style="text-align:center;font-size:7.5pt;">Centre Summary &middot; ' . e($overview['cycle']['title'] . ' - ' . $overview['cycle']['month_year']) . ' &middot; Page {PAGENO} of {nbpg}</div>');
        $mpdf->WriteHTML($html);
        return $mpdf->Output('', 'S');
    }

    /** One duty letter per staff member, each starting on a new page. */
    public static function renderDutyLettersPdf(array $overview, array $staff, array $extras = []): string
    {
        $branding = self::brandingParams();
        $mpdf = self::newMpdf('A4');
        self::draftWatermark($mpdf, $overview['roster']);
        foreach (array_values($staff) as $i => $person) {
            if ($i > 0) {
                $mpdf->AddPage();
            }
            $mpdf->WriteHTML(View::renderPartial('pdf/duty-letter', $branding + [
                'cycle' => $overview['cycle'],
                'person' => $person,
                'issuedOn' => $extras['issued_on'] ?? date('Y-m-d'),
                'serial' => $extras['serials'][$person['staff_id']] ?? ($extras['serial'] ?? null),
                'tag' => $extras['tag'] ?? null,
                'note' => $extras['note'] ?? null,
            ]));
        }
        return $mpdf->Output('', 'S');
    }

    /**
     * Remuneration form ("Remuneration for Invigilation Duties"), one per person, each starting on a new page.
     * @param list<array> $forms DutyRemunerationService::form() results
     */
    public static function renderRemunerationPdf(array $overview, array $forms): string
    {
        $branding = self::brandingParams();
        $mpdf = self::newMpdf('A4');
        self::draftWatermark($mpdf, $overview['roster']);
        foreach (array_values($forms) as $i => $form) {
            if ($i > 0) {
                $mpdf->AddPage();
            }
            $mpdf->WriteHTML(View::renderPartial('pdf/remuneration-form', $branding + ['form' => $form]));
        }
        return $mpdf->Output('', 'S');
    }

    /** Programme x semester tick list (which semesters of each programme have papers), landscape. */
    public static function renderSemesterMatrixPdf(array $params): string
    {
        $html = View::renderPartial('pdf/semester-matrix', self::brandingParams() + [
            'cycleTitle' => $params['cycleTitle'],
            'cycleMonthYear' => $params['cycleMonthYear'],
            'semesters' => $params['semesters'],
            'rows' => $params['rows'],
            'part' => $params['part'] ?? null,
            'issuedOn' => $params['issuedOn'] ?? date('Y-m-d'),
            'serial' => $params['serial'] ?? null,
            'note' => $params['note'] ?? null,
            'tag' => $params['tag'] ?? null,
        ]);

        $mpdf = self::newMpdf('A4-L', ['margin_left' => 12, 'margin_right' => 12, 'margin_top' => 12, 'margin_bottom' => 14]);
        $mpdf->SetHTMLFooter('<div style="text-align:center;font-size:9px;">Page {PAGENO} of {nbpg}</div>');
        $mpdf->WriteHTML($html);
        return $mpdf->Output('', 'S');
    }

    public static function renderOverallPdf(array $params): string
    {
        $html = View::renderPartial('pdf/overall', [
            'cycleTitle' => $params['cycleTitle'],
            'cycleMonthYear' => $params['cycleMonthYear'],
            'rows' => $params['rows'],
            'issuedOn' => $params['issuedOn'] ?? date('Y-m-d'),
            'serial' => $params['serial'] ?? null,
            'note' => $params['note'] ?? null,
            'tag' => $params['tag'] ?? null,
        ]);

        $mpdf = self::newMpdf('A4-L');
        $mpdf->SetHTMLFooter('<div style="text-align:center;font-size:9px;">Page {PAGENO} of {nbpg}</div>');
        $mpdf->WriteHTML($html);
        return $mpdf->Output('', 'S');
    }
}

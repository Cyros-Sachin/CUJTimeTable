<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\HttpException;

/**
 * Remuneration form ("Proforma for Invigilation Duties") for staff whose duties are all over: filled in
 * from the roster except the PAN and the signatures, and emailed to each person as a PDF.
 *
 * A duty counts as performed once its session has ended (server time); the system holds no attendance,
 * so anyone who was absent must be left out by hand. Reserve duties are counted only when asked for.
 * The Superintendent / Deputy Superintendents have no per-session duties and get no form.
 */
class DutyRemunerationService
{
    /** Rs. per duty, as printed on the form. */
    public const RATE = 350;

    private const TABLE = 'duty_remuneration_emails';

    private static function isOver(array $duty): bool
    {
        return $duty['exam_date'] . ' ' . $duty['end_time'] <= date('Y-m-d H:i:s');
    }

    /** @return list<array> the person's duties that are paid */
    private static function counted(array $person, bool $withReserve): array
    {
        return array_values(array_filter($person['duties'], static fn ($d) => $withReserve || $d['role'] !== 'RESERVE'));
    }

    /** True when the person has paid duties and every one of them is over. */
    public static function isComplete(array $person, bool $withReserve): bool
    {
        $duties = self::counted($person, $withReserve);
        return $duties && count(array_filter($duties, self::isOver(...))) === count($duties);
    }

    /** Adds remuneration {invigilator, reserve, invigilator_left, reserve_left, status, ...} per staff_load row, and remuneration_rate. */
    public static function annotate(array $overview): array
    {
        $latest = DutyLetterMailService::latest((int) $overview['roster']['id'], self::TABLE);
        foreach ($overview['staff_load'] as &$person) {
            $n = ['invigilator' => 0, 'reserve' => 0, 'invigilator_left' => 0, 'reserve_left' => 0];
            foreach ($person['duties'] as $d) {
                $n[($d['role'] === 'RESERVE' ? 'reserve' : 'invigilator') . (self::isOver($d) ? '' : '_left')]++;
            }
            $person['remuneration'] = $n + DutyLetterMailService::statusFor($latest[$person['staff_id']] ?? null, $person);
        }
        unset($person);
        $overview['remuneration_rate'] = self::RATE;
        return $overview;
    }

    /**
     * One form's data.
     * @return array{person:array,duties:list<array>,count:int,rate:int,amount:int}
     */
    public static function form(array $person, bool $withReserve): array
    {
        $duties = self::counted($person, $withReserve);
        return ['person' => $person, 'duties' => $duties, 'count' => count($duties), 'rate' => self::RATE, 'amount' => count($duties) * self::RATE];
    }

    /** Emails one person their form and logs the attempt. Returns their new status. */
    public static function send(array $overview, int $staffId, bool $withReserve, int $userId): array
    {
        $rosterId = (int) $overview['roster']['id'];
        if ($overview['roster']['status'] !== 'PUBLISHED') {
            throw new HttpException(409, 'ROSTER_NOT_PUBLISHED', 'Publish the duty roster before emailing remuneration forms');
        }
        if (!Mailer::configured()) {
            throw new HttpException(409, 'MAIL_NOT_CONFIGURED', 'Email is not set up on the server (SMTP_HOST is empty in .env)');
        }
        $person = array_column($overview['staff_load'], null, 'staff_id')[$staffId] ?? null;
        if (!$person || !self::counted($person, $withReserve)) {
            throw new HttpException(404, 'NOT_FOUND', 'This staff member has no duties to be paid for in this roster');
        }
        if (!self::isComplete($person, $withReserve)) {
            throw new HttpException(409, 'DUTIES_NOT_COMPLETED', "{$person['name']} still has duties to perform");
        }
        $email = trim((string) ($person['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException(422, 'NO_EMAIL', "{$person['name']} has no valid email address. Add it in Admin > Duty Staff.");
        }

        $form = self::form($person, $withReserve);
        $msg = self::message($overview['cycle'], $form);
        $file = 'Remuneration_Form_' . preg_replace('/[^a-z0-9]+/i', '_', $person['employee_code']) . '.pdf';
        $result = Mailer::send($email, $msg['subject'], $msg['text'], $msg['html'], [
            ['name' => $file, 'type' => 'application/pdf', 'content' => PdfService::renderRemunerationPdf($overview, [$form])],
        ]);

        Db::conn()->prepare(
            'INSERT INTO ' . self::TABLE . ' (roster_id, staff_id, email, status, error, duties_hash, duty_count, amount, sent_by)
             VALUES (:r, :s, :e, :st, :err, :h, :n, :a, :u)'
        )->execute([
            'r' => $rosterId, 's' => $staffId, 'e' => $email,
            'st' => $result['sent'] ? 'SENT' : 'FAILED', 'err' => $result['error'] !== null ? mb_substr($result['error'], 0, 500) : null,
            'h' => DutyLetterMailService::dutiesHash($person), 'n' => $form['count'], 'a' => $form['amount'], 'u' => $userId,
        ]);

        return DutyLetterMailService::statusFor(DutyLetterMailService::latest($rosterId, self::TABLE)[$staffId] ?? null, $person);
    }

    /** @return array{subject:string,text:string,html:string} */
    private static function message(array $cycle, array $form): array
    {
        $exam = $cycle['title'] . ' - ' . $cycle['month_year'];
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $name = $form['person']['name'];
        $sum = "{$form['count']} " . ($form['count'] === 1 ? 'duty' : 'duties') . " x Rs. {$form['rate']}/- = Rs. " . number_format($form['amount']) . '/-';
        $steps = [
            'Check the details and the list of duties.',
            'Write your PAN Card No. (it is left blank).',
            'Sign the form, get it signed by the Superintendent and submit it to the Examination Cell.',
        ];

        $text = implode("\n", array_merge([
            "Dear {$name},",
            '',
            "Thank you for performing your invigilation duties in the {$exam}.",
            "Your remuneration form is attached, already filled in: {$sum}.",
            '',
            'Please print it and:',
        ], array_map(static fn ($i, $s) => ($i + 1) . '. ' . $s, array_keys($steps), $steps), [
            '',
            'If anything is wrong, please inform the Examination Cell before signing.',
            '',
            'Regards,',
            'Examination Cell, Central University of Jammu',
        ]));
        $html = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#1f2937;max-width:620px">'
            . '<p>Dear ' . $e($name) . ',</p>'
            . '<p>Thank you for performing your invigilation duties in the <strong>' . $e($exam) . '</strong>.<br />'
            . 'Your remuneration form is attached, already filled in: <strong>' . $e($sum) . '</strong>.</p>'
            . '<p>Please print it and:</p><ol>' . implode('', array_map(static fn ($s) => '<li>' . $e($s) . '</li>', $steps)) . '</ol>'
            . '<p>If anything is wrong, please inform the Examination Cell before signing.</p>'
            . '<p style="color:#6b7280">Examination Cell, Central University of Jammu</p></div>';

        return ['subject' => "Remuneration form for invigilation duties - {$exam}", 'text' => $text, 'html' => $html];
    }
}

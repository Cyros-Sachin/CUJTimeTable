<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\HttpException;

/**
 * Emails each invigilator their own duty letter (PDF attached) and tracks who received it.
 * Every attempt is logged in duty_letter_emails; the latest row per staff member is their status.
 * A letter counts as "changed" when the person's duties no longer match what was emailed.
 */
class DutyLetterMailService
{
    /**
     * Letter serials for $staffIds (in letter order), from the typed starting serial $start, e.g.
     * "CUJ/Exam/Invigilation/2026/101" -> .../101, .../102, ... A person who already has a serial with the
     * same prefix keeps it; everyone else gets the next number after max(start - 1, highest used). A serial
     * without trailing digits is the same on every letter. Saved only when $save (a published roster), so
     * draft downloads do not use numbers up.
     *
     * @param list<int> $staffIds
     * @return array<int,string> staff id => serial ([] when no serial was typed)
     */
    public static function assignSerials(int $rosterId, array $staffIds, ?string $start, bool $save): array
    {
        $start = trim((string) $start);
        if ($start === '' || !$staffIds) {
            return [];
        }
        if (!preg_match('/^(.*?)(\d+)$/u', $start, $m)) {
            return array_fill_keys($staffIds, $start);
        }
        [$prefix, $digits] = [$m[1], $m[2]];
        $first = (int) $digits;
        $width = strlen($digits);
        $format = static fn (int $n): string => $prefix . str_pad((string) $n, $width, '0', STR_PAD_LEFT);

        return Db::transaction(function (\PDO $pdo) use ($rosterId, $staffIds, $prefix, $first, $format, $save) {
            $pdo->prepare('SELECT id FROM duty_rosters WHERE id = :r FOR UPDATE')->execute(['r' => $rosterId]); // one assigner at a time
            $stmt = $pdo->prepare('SELECT staff_id, serial, number FROM duty_letter_serials WHERE roster_id = :r AND prefix = :p');
            $stmt->execute(['r' => $rosterId, 'p' => $prefix]);
            $have = [];
            $max = 0;
            foreach ($stmt->fetchAll() as $row) {
                $have[(int) $row['staff_id']] = $row['serial'];
                $max = max($max, (int) $row['number']);
            }
            $next = max($first, $max + 1);
            $save = $save ? $pdo->prepare(
                'INSERT INTO duty_letter_serials (roster_id, staff_id, serial, prefix, number) VALUES (:r, :s, :serial, :p, :n)
                 ON DUPLICATE KEY UPDATE serial = VALUES(serial), prefix = VALUES(prefix), number = VALUES(number), assigned_at = CURRENT_TIMESTAMP'
            ) : null;
            $out = [];
            foreach ($staffIds as $sid) {
                if (isset($have[$sid])) {
                    $out[$sid] = $have[$sid];
                    continue;
                }
                $out[$sid] = $format($next);
                $save?->execute(['r' => $rosterId, 's' => $sid, 'serial' => $out[$sid], 'p' => $prefix, 'n' => $next]);
                $next++;
            }
            return $out;
        });
    }

    /** Fingerprint of one staff_load row's duties (date, slot, role, room). */
    public static function dutiesHash(array $person): string
    {
        $parts = array_map(static fn ($d) => [$d['exam_date'], (int) $d['time_slot_id'], $d['role'], (string) ($d['room'] ?? $d['centre'] ?? '')], $person['duties']);
        // Whole-exam roles change the letter too (added only when set, so older hashes stay valid).
        if (!empty($person['is_superintendent'])) {
            $parts[] = ['SUPERINTENDENT'];
        }
        if (!empty($person['deputy_centre'])) {
            $parts[] = ['DEPUTY', $person['deputy_centre'], count($person['deputy_sessions'] ?? [])];
        }
        return sha1((string) json_encode($parts));
    }

    /**
     * @param string $table duty_letter_emails or a log table with the same columns; never user input
     * @return array<int,array> staff_id => latest log row for the roster
     */
    public static function latest(int $rosterId, string $table = 'duty_letter_emails'): array
    {
        $stmt = Db::conn()->prepare(
            "SELECT t.staff_id, t.email, t.status, t.error, t.duties_hash, t.sent_at
             FROM {$table} t
             JOIN (SELECT staff_id, MAX(id) AS id FROM {$table} WHERE roster_id = :r GROUP BY staff_id) m ON m.id = t.id"
        );
        $stmt->execute(['r' => $rosterId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(int) $row['staff_id']] = $row;
        }
        return $out;
    }

    /** @return array{status:?string,sent_at:?string,email:?string,error:?string,changed:bool} */
    public static function statusFor(?array $row, array $person): array
    {
        if (!$row) {
            return ['status' => null, 'sent_at' => null, 'email' => null, 'error' => null, 'changed' => false];
        }
        return [
            'status' => $row['status'], 'sent_at' => $row['sent_at'], 'email' => $row['email'], 'error' => $row['error'],
            'changed' => $row['status'] === 'SENT' && $row['duties_hash'] !== self::dutiesHash($person),
        ];
    }

    /** Adds letter_email (per staff_load row) and mail_configured to a DutyService::overview() result. */
    public static function annotate(array $overview): array
    {
        $latest = self::latest((int) $overview['roster']['id']);
        foreach ($overview['staff_load'] as &$person) {
            $person['letter_email'] = self::statusFor($latest[$person['staff_id']] ?? null, $person);
        }
        unset($person);
        $overview['mail_configured'] = Mailer::configured();
        return $overview;
    }

    /** Emails one staff member their letter and logs the attempt. Returns their new letter_email status. */
    /**
     * Turns the dialog's CC text ("a@x.in, b@y.in") into a list of addresses.
     * @return list<string>
     */
    public static function parseCc(mixed $raw): array
    {
        $list = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) ($raw ?? '')) ?: []))));
        foreach ($list as $addr) {
            if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                throw new HttpException(422, 'VALIDATION', "CC address \"{$addr}\" is not a valid email", ['cc' => 'Invalid email address']);
            }
        }
        if (count($list) > 5) {
            throw new HttpException(422, 'VALIDATION', 'At most 5 CC addresses', ['cc' => 'At most 5 addresses']);
        }
        return $list;
    }

    /** @param list<string> $cc copied on the email (e.g. Superintendent, HoD) */
    public static function send(array $overview, int $staffId, array $extras, int $userId, array $cc = []): array
    {
        if ($overview['roster']['status'] !== 'PUBLISHED') {
            throw new HttpException(409, 'ROSTER_NOT_PUBLISHED', 'Publish the duty roster before emailing letters');
        }
        if (!Mailer::configured()) {
            throw new HttpException(409, 'MAIL_NOT_CONFIGURED', 'Email is not set up on the server (SMTP_HOST is empty in .env)');
        }
        $person = null;
        foreach ($overview['staff_load'] as $row) {
            if ($row['staff_id'] === $staffId) {
                $person = $row;
                break;
            }
        }
        if (!$person || !DutyService::hasLetter($person)) {
            throw new HttpException(404, 'NOT_FOUND', 'This staff member has no duties in this roster');
        }
        $email = trim((string) ($person['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException(422, 'NO_EMAIL', "{$person['name']} has no valid email address. Add it in Admin > Duty Staff.");
        }

        $extras['serials'] = self::assignSerials((int) $overview['roster']['id'], [$staffId], $extras['serial'] ?? null, true);
        $pdf = PdfService::renderDutyLettersPdf($overview, [$person], $extras);
        $msg = self::message($overview['cycle'], $person, $extras['tag'] ?? null);
        $file = 'Duty_Letter_' . preg_replace('/[^a-z0-9]+/i', '_', $person['employee_code']) . '.pdf';
        $result = Mailer::send($email, $msg['subject'], $msg['text'], $msg['html'], [
            ['name' => $file, 'type' => 'application/pdf', 'content' => $pdf],
        ], array_values(array_filter($cc, static fn ($a) => strcasecmp($a, $email) !== 0)));

        Db::conn()->prepare(
            'INSERT INTO duty_letter_emails (roster_id, staff_id, email, status, error, duties_hash, duty_count, sent_by)
             VALUES (:r, :s, :e, :st, :err, :h, :n, :u)'
        )->execute([
            'r' => $overview['roster']['id'], 's' => $staffId, 'e' => $email,
            'st' => $result['sent'] ? 'SENT' : 'FAILED', 'err' => $result['error'] !== null ? mb_substr($result['error'], 0, 500) : null,
            'h' => self::dutiesHash($person), 'n' => $person['total'], 'u' => $userId,
        ]);

        return self::statusFor(self::latest((int) $overview['roster']['id'])[$staffId] ?? null, $person);
    }

    /** @return array{subject:string,text:string,html:string} */
    private static function message(array $cycle, array $person, ?string $tag = null): array
    {
        $exam = $cycle['title'] . ' - ' . $cycle['month_year'];
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $role = static fn (string $r): string => DutyService::roleLabel($r);

        $lines = [];
        $rows = '';
        // Whole-exam roles first: Superintendent, or Deputy Superintendent of one centre.
        $wholeExam = [];
        if (!empty($person['is_superintendent'])) {
            $wholeExam[] = ['Superintendent', 'Whole examination', $person['superintendent_sessions'] ?? []];
        }
        if (!empty($person['deputy_centre'])) {
            $wholeExam[] = ['Deputy Superintendent', 'Centre: ' . $person['deputy_centre'], $person['deputy_sessions'] ?? []];
        }
        foreach ($wholeExam as [$label, $where, $sessions]) {
            $dates = array_values(array_unique(array_column($sessions, 'exam_date')));
            $when = $dates ? 'All sessions, ' . ddmmyyyy($dates[0]) . ' to ' . ddmmyyyy($dates[count($dates) - 1]) . ' (' . count($dates) . ' days)' : 'All sessions';
            $lines[] = '- ' . $when . ': ' . $label . ', ' . $where;
            $rows .= '<tr><td style="padding:4px 10px;border:1px solid #d1d5db">' . $e($when) . '</td>'
                . '<td style="padding:4px 10px;border:1px solid #d1d5db"><strong>' . $e($label) . '</strong></td>'
                . '<td style="padding:4px 10px;border:1px solid #d1d5db">' . $e($where) . '</td></tr>';
        }
        foreach ($person['duties'] as $d) {
            $when = ddmmyyyy($d['exam_date']) . ' (' . $d['weekday'] . '), ' . $d['time_slot_label'];
            $place = DutyService::dutyPlace($d);
            $where = $place ?? '—';
            $lines[] = '- ' . $when . ': ' . $role($d['role']) . ($place !== null ? ', ' . $place : '');
            $rows .= '<tr><td style="padding:4px 10px;border:1px solid #d1d5db">' . $e($when) . '</td>'
                . '<td style="padding:4px 10px;border:1px solid #d1d5db">' . $e($role($d['role'])) . '</td>'
                . '<td style="padding:4px 10px;border:1px solid #d1d5db">' . $e($where) . '</td></tr>';
        }

        $text = implode("\n", array_merge([
            "Dear {$person['name']},",
            '',
            "You have been assigned the following examination duties for the {$exam}:",
            '',
        ], $lines, [
            '',
            'Your duty letter is attached.',
            '',
            'Regards,',
            'Examination Cell, Central University of Jammu',
        ]));
        $html = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#1f2937;max-width:620px">'
            . '<p>Dear ' . $e($person['name']) . ',</p>'
            . '<p>You have been assigned the following examination duties for the <strong>' . $e($exam) . '</strong>:</p>'
            . '<table style="border-collapse:collapse;margin:8px 0 12px">'
            . '<tr style="background:#f3f4f6"><th style="padding:4px 10px;border:1px solid #d1d5db;text-align:left">Date &amp; session</th>'
            . '<th style="padding:4px 10px;border:1px solid #d1d5db;text-align:left">Duty</th>'
            . '<th style="padding:4px 10px;border:1px solid #d1d5db;text-align:left">Room / Centre</th></tr>'
            . $rows . '</table>'
            . '<p>Your duty letter is attached.</p>'
            . '<p style="color:#6b7280">Examination Cell, Central University of Jammu</p></div>';

        $tag = trim((string) $tag);
        $subject = ($tag !== '' ? "{$tag}: " : '') . "Examination duty letter - {$exam}";
        if ($tag !== '') {
            $text = "This is the {$tag} duty letter; it replaces the one sent earlier.\n\n" . $text;
            $html = '<p style="font-family:Arial,sans-serif;font-weight:bold">This is the ' . $e($tag) . ' duty letter; it replaces the one sent earlier.</p>' . $html;
        }
        return ['subject' => $subject, 'text' => $text, 'html' => $html];
    }
}

<?php
declare(strict_types=1);

namespace App;

final class Mailer
{
    public static function send(string $to, string $subject, string $text): void
    {
        $site = Settings::get('site_name');
        $text .= "\n\n$site\n" . config('base_url') . "\n";
        $mail = config('mail');

        if ($mail['transport'] === 'log') {
            $dir = __DIR__ . '/../storage';
            is_dir($dir) || mkdir($dir, 0770, true);
            file_put_contents("$dir/mail.log", "To: $to\nSubject: $subject\n\n$text\n----\n", FILE_APPEND | LOCK_EX);
            return;
        }

        $encode = fn (string $s): string => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $ok = mail($to, $encode($subject), chunk_split(base64_encode($text)), [
            'From' => $encode($site) . " <{$mail['from']}>",
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'base64',
        ], '-f' . $mail['from']);
        if (!$ok) {
            error_log("Could not send email: $subject");
            throw new ApiError(503, 'We could not send the email just now. Please try again in a few minutes.');
        }
    }
}

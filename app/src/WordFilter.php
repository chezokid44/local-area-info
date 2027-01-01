<?php
declare(strict_types=1);

namespace App;

/** Checks what people write against the blocked words list in the admin area. */
final class WordFilter
{
    private static ?array $words = null;
    private const LOOKALIKES = ['@' => 'a', '4' => 'a', '3' => 'e', '1' => 'i', '!' => 'i', '0' => 'o', '$' => 's', '5' => 's', '7' => 't'];

    /** Lower case, without accents, and with common stand-ins such as $ for s swapped back. */
    private static function plain(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[\x{200B}-\x{200F}\x{00AD}\x{FEFF}]/u', '', $text);
        $text = strtr($text, ['à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u']);
        return strtr($text, self::LOOKALIKES);
    }

    /** The first blocked word found, or null. In a username, words are matched anywhere. */
    public static function find(string $text, bool $anywhere = false): ?string
    {
        self::$words ??= Db::all('SELECT word, inside FROM blocked_words');
        $plain = self::plain($text);
        foreach (self::$words as ['word' => $word, 'inside' => $inside]) {
            // Allow repeated letters (fuuuck) and dots, dashes, stars or underscores between letters (f.u.c.k).
            $letters = array_map(fn (string $c): string => preg_quote($c, '/') . '+', mb_str_split(self::plain($word)));
            $pattern = implode('[.\-_*]*', $letters);
            if (!$inside && !$anywhere) {
                $pattern = '(?<![\p{L}\p{N}])' . $pattern . '(?![\p{L}\p{N}])';
            }
            // Also catch letters spelled out with spaces (f u c k), but only as a stand-alone run.
            $spaced = '(?<![\p{L}\p{N}])' . implode('\s+', array_map(fn (string $c): string => preg_quote($c, '/'), mb_str_split(self::plain($word)))) . '(?![\p{L}\p{N}])';
            if (preg_match("/$pattern|$spaced/u", $plain)) {
                return $word;
            }
        }
        return null;
    }

    /** Refuse text containing a blocked word. Keys are field names, values are the text. */
    public static function check(array $fields): void
    {
        foreach ($fields as $field => $text) {
            if (self::find($text) !== null) {
                throw new ApiError(422, 'This includes a word we don\'t allow. Please reword it.', $field);
            }
        }
    }
}

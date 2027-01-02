<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use App\Support\ArabicSearch;

/**
 * The name a new product group starts with (2 Jan 2027): the words its products' names share, in the first one's order,
 * plus an ending that says what the page holds. "جزمة حريمي تومي حمراء" and "… سوداء" give "جزمة حريمي تومي بجميع الألوان".
 * Too little in common = an empty box, and the team types a name. Always editable.
 *
 * i18n-exempt-file: catalogue data - the Arabic here becomes a group's Arabic name on the shops, never a label of the dashboard
 */
final class GroupNames
{
    /** Fewer shared words than this name nothing. */
    public const MIN_WORDS = 2;

    private const ENDINGS = [
        'color' => ['ar' => 'بجميع الألوان', 'en' => 'All colours'],
        'size' => ['ar' => 'بجميع المقاسات', 'en' => 'All sizes'],
        'color+size' => ['ar' => 'بجميع الألوان والمقاسات', 'en' => 'All colours and sizes'],
        'other' => ['ar' => 'بجميع الخيارات', 'en' => 'All options'],
    ];

    /** Words that mean nothing at the end of a name. */
    private const DANGLING = ['-', '–', '|', ',', '،', '/', '&', '+', 'and', 'with', 'in', 'for', 'of', 'the', 'a', 'by', 'color', 'colour', 'size', 'و', 'في', 'من', 'مع', 'ب', 'لون', 'باللون', 'بلون', 'اللون', 'مقاس', 'المقاس'];

    /**
     * @param  list<string>  $titles
     * @param  'ar'|'en'  $locale
     */
    public static function suggest(array $titles, bool $color, bool $size, bool $other, string $locale): string
    {
        $words = self::shared($titles);
        if (count($words) < self::MIN_WORDS) {
            return '';
        }
        $ending = self::ENDINGS[$other || ! ($color || $size) ? 'other' : ($color && $size ? 'color+size' : ($color ? 'color' : 'size'))][$locale];

        return mb_substr(implode(' ', $words), 0, 191 - mb_strlen($ending) - 3).($locale === 'en' ? ' - ' : ' ').$ending;
    }

    /**
     * @param  list<string>  $titles
     * @return list<string>
     */
    public static function shared(array $titles): array
    {
        $titles = array_values(array_filter(array_map(trim(...), $titles), fn (string $t): bool => $t !== ''));
        if (count($titles) < 2) {
            return [];
        }
        $split = fn (string $t): array => array_values(array_filter(preg_split('/\s+/u', $t) ?: [], fn (string $w): bool => $w !== ''));
        $left = array_map(fn (string $t): array => array_count_values(array_map(self::key(...), $split($t))), array_slice($titles, 1));
        $out = [];
        foreach ($split($titles[0]) as $word) {
            $key = self::key($word);
            foreach ($left as $counts) {
                if (($counts[$key] ?? 0) < 1) {
                    continue 2;
                }
            }
            foreach ($left as $i => $counts) {
                $left[$i][$key] = $counts[$key] - 1;
            }
            $out[] = $word;
        }
        while ($out !== [] && in_array(mb_strtolower(end($out)), self::DANGLING, true)) {
            array_pop($out);
        }
        while ($out !== [] && in_array($out[0], ['-', '–', '|', ',', '،', '/', '&', '+'], true)) {
            array_shift($out);
        }
        if ($out !== []) {
            $out[count($out) - 1] = rtrim($out[count($out) - 1], ",،-–/|");
        }

        return array_values(array_filter($out, fn (string $w): bool => $w !== ''));
    }

    /** One spelling of a word, so "Women's," and "women's" are one. */
    private static function key(string $word): string
    {
        $key = preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', ArabicSearch::normalise(mb_strtolower($word)));

        return is_string($key) && $key !== '' ? $key : $word;
    }
}

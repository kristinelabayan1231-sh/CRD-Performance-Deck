<?php

namespace App\Support;

use App\Models\PancakeShortcut;

/**
 * Reads the text copied from Power Text's Import / Export box: a JSON object of shortcut → text, e.g.
 * {"aaa": "Exclusive Repeat Customer Offer…", "cc": "Pa reply po ng YES"}. A list of {shortcut, text} objects works
 * too. Power Text texts can hold HTML: line breaks stay, other tags are dropped, since chats are plain text.
 */
class PowerTextImport
{
    /**
     * @return array{shortcuts: list<array{keyword: string, text: string}>, skipped: list<string>, error: string|null}
     */
    public static function parse(string $pasted): array
    {
        $data = json_decode(trim($pasted), true);

        if (! is_array($data) || $data === []) {
            return ['shortcuts' => [], 'skipped' => [], 'error' => 'That isn\'t Power Text\'s export. In Power Text open Options → Import / Export, copy everything in the box and paste it here.'];
        }

        $pairs = array_is_list($data)
            ? array_map(fn ($row) => is_array($row) ? [(string) ($row['shortcut'] ?? $row['keyword'] ?? ''), $row['text'] ?? $row['expansion'] ?? null] : ['', null], $data)
            : array_map(null, array_map('strval', array_keys($data)), array_values($data));

        $shortcuts = [];
        $skipped = [];

        foreach ($pairs as [$keyword, $text]) {
            $normalized = PancakeShortcut::normalizeKeyword($keyword);
            $plain = is_string($text) ? self::plainText($text) : '';

            if (! preg_match(PancakeShortcut::KEYWORD_PATTERN, $normalized) || $plain === '') {
                $skipped[] = $keyword === '' ? '(no shortcut)' : $keyword;

                continue;
            }

            $shortcuts[$normalized] = ['keyword' => $normalized, 'text' => $plain];
        }

        return ['shortcuts' => array_values($shortcuts), 'skipped' => $skipped, 'error' => null];
    }

    /** HTML from Power Text to chat text (plain text, "<3" included, stays as is): <br>, </p> and </div> become new lines, other tags go, entities decode. */
    public static function plainText(string $text): string
    {
        if (preg_match('~</?[a-z][^>]*>~i', $text)) {
            $text = preg_replace('~<br\s*/?>|</(p|div|li)>~i', "\n", $text) ?? $text;
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $text = str_replace("\r\n", "\n", $text);

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }
}

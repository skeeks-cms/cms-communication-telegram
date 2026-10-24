<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\communication\telegram;

/**
 * The HTML of an employee's reply as Telegram renders it (parse_mode HTML):
 * only b, i, u, s, a href, code, pre, blockquote; no attributes but href;
 * paragraphs and line breaks become new lines (Telegram has no <br>); text
 * escaped with &lt; &gt; &amp; (other named entities are not supported).
 */
final class TelegramHtml
{
    private const TAGS = [
        'b' => 'b', 'strong' => 'b', 'i' => 'i', 'em' => 'i', 'u' => 'u', 'ins' => 'u',
        's' => 's', 'strike' => 's', 'del' => 's', 'code' => 'code', 'pre' => 'pre', 'blockquote' => 'blockquote',
    ];
    private const BLOCKS = ['p', 'div', 'li', 'ul', 'ol', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'tr', 'table'];

    public static function convert(string $html): string
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $body = $document->getElementsByTagName('body')->item(0);
        $result = $body ? self::children($body, false) : '';
        // Block edges (\0) are one line break however many meet; a <br> at the end of a block adds none.
        $result = preg_replace(["~ *\x00 *~", "~\x00+~", "~\n?\x00\n?~"], ["\x00", "\x00", "\n"], $result);
        $result = preg_replace("~[ \t]+\n~u", "\n", (string)$result);
        $result = preg_replace("~\n{3,}~u", "\n\n", (string)$result);

        return trim((string)$result);
    }

    private static function children(\DOMNode $node, bool $pre): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::node($child, $pre);
        }

        return $out;
    }

    private static function node(\DOMNode $node, bool $pre): string
    {
        if ($node instanceof \DOMText) {
            $text = str_replace("\u{00A0}", ' ', $node->nodeValue);
            if (!$pre) {
                $text = preg_replace('~\s+~u', ' ', $text);
            }
            return htmlspecialchars((string)$text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if (!$node instanceof \DOMElement) {
            return '';
        }
        $tag = strtolower($node->tagName);
        if ($tag === 'br') {
            return "\n";
        }
        if (in_array($tag, ['script', 'style', 'head'], true)) {
            return '';
        }
        $inner = self::children($node, $pre || $tag === 'pre');
        if ($tag === 'a') {
            $href = trim($node->getAttribute('href'));
            if ($href === '' || !preg_match('~^(https?://|mailto:|tel:|tg://)~i', $href)) {
                return $inner;
            }
            return '<a href="'.htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'">'.$inner.'</a>';
        }
        if (isset(self::TAGS[$tag])) {
            $name = self::TAGS[$tag];
            $inner = trim($inner) === '' ? '' : '<'.$name.'>'.$inner.'</'.$name.'>';
            return in_array($tag, ['pre', 'blockquote'], true) ? "\x00".$inner."\x00" : $inner;
        }
        if (in_array($tag, self::BLOCKS, true)) {
            if ($tag === 'li') {
                $inner = '• '.trim($inner);
            } elseif ($tag[0] === 'h') {
                $inner = '<b>'.trim($inner).'</b>';
            }
            return "\x00".trim($inner, ' ')."\x00";
        }

        return $inner;
    }
}

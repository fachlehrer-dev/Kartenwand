<?php
declare(strict_types=1);

/* ------------------------------------------------------------------ *
 * Rich-Text der Karten
 *
 *  Gespeichert wird das JSON-Dokument des Editors (Tiptap/ProseMirror),
 *  NICHT HTML. Hier wird es auf erlaubte Knoten und Formatierungen
 *  reduziert; das Frontend baut daraus DOM-Elemente (ohne innerHTML).
 * ------------------------------------------------------------------ */

const RT_BLOCKS = ['doc', 'paragraph', 'bulletList', 'orderedList', 'listItem', 'blockquote'];
const RT_INLINE = ['text', 'hardBreak'];
const RT_MARKS = ['bold', 'italic', 'underline', 'strike', 'link'];
const RT_MAX_NODES = 3000;

/**
 * Bereinigt ein Dokument. Akzeptiert JSON-String oder Array.
 * Klartext (ältere Karten, Gäste-Fallback) wird in Absätze umgewandelt.
 */
function rt_sanitize($input): ?array
{
    if (is_string($input)) {
        $t = trim($input);
        if ($t === '') {
            return null;
        }
        $d = json_decode($t, true);
        $input = is_array($d) ? $d : rt_from_text($input);
    }
    if (!is_array($input) || ($input['type'] ?? '') !== 'doc') {
        return null;
    }
    $count = 0;
    $doc = rt_node($input, $count, 0);
    if (!$doc || empty($doc['content'])) {
        return null;
    }
    return rt_is_empty($doc) ? null : $doc;
}

function rt_node(array $n, int &$count, int $depth): ?array
{
    if (++$count > RT_MAX_NODES || $depth > 12) {
        return null;
    }
    $type = (string)($n['type'] ?? '');
    if ($type === 'text') {
        $text = clean_text($n['text'] ?? '', 20000, false, false); // entschärfen, Leerzeichen behalten
        if ($text === '') {
            return null;
        }
        $out = ['type' => 'text', 'text' => mb_substr($text, 0, 20000)];
        $marks = [];
        foreach ((array)($n['marks'] ?? []) as $m) {
            $mt = (string)($m['type'] ?? '');
            if (!in_array($mt, RT_MARKS, true)) {
                continue;
            }
            if ($mt === 'link') {
                $href = rt_safe_href((string)($m['attrs']['href'] ?? ''));
                if ($href === null) {
                    continue;
                }
                $marks[] = ['type' => 'link', 'attrs' => ['href' => $href]];
            } else {
                $marks[] = ['type' => $mt];
            }
        }
        if ($marks) {
            $out['marks'] = $marks;
        }
        return $out;
    }
    if ($type === 'hardBreak') {
        return ['type' => 'hardBreak'];
    }
    if (!in_array($type, RT_BLOCKS, true)) {
        // Unbekannte Blöcke: Inhalt als Absatz retten
        if (!empty($n['content'])) {
            $type = 'paragraph';
        } else {
            return null;
        }
    }
    $out = ['type' => $type];
    if ($type === 'orderedList') {
        $start = (int)($n['attrs']['start'] ?? 1);
        if ($start > 1) {
            $out['attrs'] = ['start' => min($start, 9999)];
        }
    }
    $children = [];
    foreach ((array)($n['content'] ?? []) as $c) {
        if (is_array($c) && ($x = rt_node($c, $count, $depth + 1))) {
            $children[] = $x;
        }
    }
    if ($children) {
        $out['content'] = $children;
    }
    return $out;
}

function rt_safe_href(string $href): ?string
{
    $href = trim($href);
    if (preg_match('~^(https?://|mailto:)~i', $href) && !preg_match('/[\s<>"]/', $href) && strlen($href) <= 2000) {
        return $href;
    }
    return null;
}

function rt_from_text(string $text): array
{
    $paras = [];
    $text = clean_text($text, 20000);
    foreach (preg_split('/\R{2,}/u', $text) ?: [] as $block) {
        $content = [];
        foreach (preg_split('/\R/u', $block) ?: [] as $i => $line) {
            if ($i > 0) {
                $content[] = ['type' => 'hardBreak'];
            }
            if ($line !== '') {
                $content[] = ['type' => 'text', 'text' => $line];
            }
        }
        $paras[] = ['type' => 'paragraph'] + ($content ? ['content' => $content] : []);
    }
    return ['type' => 'doc', 'content' => $paras];
}

function rt_plain(?array $doc): string
{
    if (!$doc) {
        return '';
    }
    $out = '';
    $walk = function (array $n) use (&$walk, &$out) {
        if (($n['type'] ?? '') === 'text') {
            $out .= $n['text'];
        } elseif (($n['type'] ?? '') === 'hardBreak') {
            $out .= "\n";
        }
        foreach ($n['content'] ?? [] as $c) {
            $walk($c);
        }
        if (in_array($n['type'] ?? '', ['paragraph', 'listItem'], true)) {
            $out .= "\n";
        }
    };
    $walk($doc);
    return trim($out);
}

function rt_is_empty(array $doc): bool
{
    return rt_plain($doc) === '';
}

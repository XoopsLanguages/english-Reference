<?php

declare(strict_types=1);

/*
 * Checks the corrections that a XOOPS site sends (System > Languages > Translate > Send
 * corrections) and writes the good ones into the language files.
 *
 *     php apply_corrections.php <english-Reference> <language repository> <message> <report>
 *
 * The message is untrusted. It is only read as JSON, never as code, and only a text that
 * English has can change. The report is Markdown for the pull request. Exit code 1 means that
 * the message could not be used at all; the report says why.
 */

const FORMAT     = 'xoops-translation-corrections';
const MAX_TEXTS  = 100;
const MAX_LENGTH = 5000;

/**
 * The texts of a language file: define('KEY', 'text') and 'KEY' => 'text', also in groups.
 *
 * @return array{texts: array<string, array<string, array{value: string|null, start: int, length: int}>>, ends: array<string, int>}
 *         texts by group and key, and the position where each group ends; define() texts are in the group ""
 */
function readTexts(string $code): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn (PhpToken $token): bool => !$token->isIgnorable()));
    $texts  = $ends = [];
    $groups = [];
    $string = static fn (?PhpToken $token): bool => null !== $token && $token->is(T_CONSTANT_ENCAPSED_STRING);
    foreach ($tokens as $i => $token) {
        $next = static fn (int $offset): ?PhpToken => $tokens[$i + $offset] ?? null;
        if ($token->is(T_STRING) && 'define' === strtolower($token->text) && '(' === $next(1)?->text && $string($next(2)) && ',' === $next(3)?->text) {
            $literal = $string($next(4)) && ')' === $next(5)?->text;
            $texts[''][unquote($next(2)->text)] ??= entry($literal ? $next(4) : null);
        } elseif ('[' === $token->text) {
            $groups[] = $string($tokens[$i - 2] ?? null) && '=>' === $tokens[$i - 1]->text ? unquote($tokens[$i - 2]->text) : '';
        } elseif (']' === $token->text) {
            $ends[(string) array_pop($groups)] ??= $token->pos;
        } elseif ($string($token) && '=>' === $next(1)?->text && '[' !== $next(2)?->text && [] !== $groups) {
            $literal = $string($next(2)) && in_array($next(3)?->text, [',', ']'], true);
            $texts[(string) end($groups)][unquote($token->text)] ??= entry($literal ? $next(2) : null);
        }
    }

    return ['texts' => $texts, 'ends' => $ends];
}

/** @return array{value: string|null, start: int, length: int} the value is null if the file calculates it */
function entry(?PhpToken $token): array
{
    return null === $token
        ? ['value' => null, 'start' => 0, 'length' => 0]
        : ['value' => unquote($token->text), 'start' => $token->pos, 'length' => strlen($token->text)];
}

function unquote(string $literal): string
{
    $text = substr($literal, 1, -1);

    return "'" === $literal[0] ? strtr($text, ['\\\\' => '\\', "\\'" => "'"]) : stripcslashes($text);
}

function quote(string $text): string
{
    return "'" . strtr($text, ['\\' => '\\\\', "'" => "\\'"]) . "'";
}

/** @return list<string> placeholders for sprintf(); numbered ones may move, others keep their order */
function placeholdersOf(string $text): array
{
    preg_match_all('/%%|%(?:\d+\$)?[-+0]*\d*(?:\.\d+)?[bcdeEfFgGhHosuxX]/', $text, $found);
    $numbered = array_values(array_filter($found[0], static fn (string $hit): bool => str_contains($hit, '$')));
    sort($numbered);

    return array_merge(array_values(array_filter($found[0], static fn (string $hit): bool => !str_contains($hit, '$'))), $numbered);
}

/** @return list<string> */
function addressesOf(string $text): array
{
    preg_match_all('~(?:https?:)?//[^\s]+|\bwww\.[^\s]+|\b[\w.+-]+@[\w-]+\.[\w.]+|\b[a-z0-9-]+\.(?:com|net|org|info|biz|io|ru|cn|xyz|top|shop|online|site|link)\b~i', $text, $found);

    return array_map('strtolower', $found[0]);
}

/** Text of a stranger for the report: no links, mentions, tables or HTML. */
function shown(?string $text): string
{
    if (null === $text) {
        return '—';
    }
    $text = trim((string) preg_replace('/\s+/u', ' ', strtr($text, ['`' => "\u{2019}", '|' => '¦'])));

    return '`' . (mb_strlen($text) > 300 ? mb_substr($text, 0, 300) . '…' : ($text === '' ? ' ' : $text)) . '`';
}

/**
 * XOOPS prints many texts inside HTML attributes, where a straight double quote ends the text.
 * The site shows typographic ones for the same reason.
 */
function typographic(string $text, string $english, ?string $current): string
{
    if (!str_contains($text, '"') || str_contains($english, '"') || str_contains((string) $current, '"')) {
        return $text;
    }

    return strtr((string) preg_replace('/(^|[\s(\[])"/u', "$1\u{201C}", $text), ['"' => "\u{201D}"]);
}

/** @return string|null the reason why a text cannot be used */
function problem(string $text, string $english, ?string $current): ?string
{
    if ('' === trim($text) || strlen($text) > MAX_LENGTH) {
        return 'the text is empty or too long';
    }
    if (1 === preg_match('/[<>\\\\]|[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text)) {
        return 'HTML, a backslash or control characters are not allowed';
    }
    if (placeholdersOf($text) !== placeholdersOf($english)) {
        return 'the placeholders, such as %s, do not fit the English text';
    }
    if ([] !== array_diff(addressesOf($text), addressesOf($english), addressesOf((string) $current))) {
        return 'a web or email address that the English text does not have';
    }

    return null;
}

/** @return array<string, mixed> */
function message(string $body): array
{
    if (strlen($body) > 300000 || 1 !== preg_match('//u', $body)) {
        throw new RuntimeException('The message is too large, or it is not UTF-8.');
    }
    $start = strpos($body, '{');
    $end   = strrpos($body, '}');
    $data  = false === $start || false === $end ? null : json_decode(substr($body, $start, $end - $start + 1), true, 8);
    if (!is_array($data)) {
        throw new RuntimeException('The message is no complete JSON. Please copy it again, from the first { to the last }.');
    }
    if (FORMAT !== ($data['format'] ?? null) || 1 !== ($data['version'] ?? null) || !is_array($data['texts'] ?? null)) {
        throw new RuntimeException('This is not a list of corrections that XOOPS writes.');
    }
    if ([] === $data['texts'] || count($data['texts']) > MAX_TEXTS) {
        throw new RuntimeException('Please send between 1 and ' . MAX_TEXTS . ' texts at once.');
    }

    return $data;
}

/**
 * The files of the pack that can hold a text, the format that XOOPS prefers first.
 *
 * @return array<string, string> group of the text by path
 */
function targets(string $folder, string $code, string $language, string $module, string $file): array
{
    $found = [];
    foreach (array_unique([$code, str_replace('-', '_', $code), (string) strtok($code, '-_')]) as $tag) {
        $found["$folder/locale/$tag/$file.php"] = '';
        if ('' !== $module && 'modinfo' !== $file) {
            $found["$folder/locale/$tag/texts.php"] = $file;
        }
    }
    $found["$folder/language/$language/$file.php"] = '';

    return array_filter($found, static fn (string $group, string $path): bool => is_file($path) && !is_link($path), ARRAY_FILTER_USE_BOTH);
}

/**
 * Checks one text and changes its file.
 *
 * @param array<mixed> $item
 *
 * @return array{state: string, note: string, current: string|null, text?: string, pack?: array{string, string, string}} the text is the one that was written
 */
function correct(array $item, string $reference, string $repository, string $language, string $code, string $version): array
{
    $bad    = static fn (string $why, ?string $current = null): array => ['state' => 'refused', 'note' => $why, 'current' => $current];
    $module = $item['module'] ?? '';
    $file   = $item['file'] ?? null;
    $key    = $item['key'] ?? null;
    $text   = $item['text'] ?? null;
    if (!is_string($module) || !is_string($file) || !is_string($key) || !is_string($text)
        || 1 !== preg_match('/^(?:[A-Za-z][A-Za-z0-9_-]{0,49})?$/D', $module)
        || 1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*(?:\/[A-Za-z0-9][A-Za-z0-9_-]*)?$/D', $file)
        || 1 !== preg_match('/^[A-Za-z_]\w{0,190}$/D', $key)) {
        return $bad('the entry is not complete');
    }
    $part    = '' === $module ? '' : "/modules/$module";
    $folder  = "$repository/core/$version/htdocs$part";
    $source  = "$reference/core/$version/htdocs$part/language/english/$file.php";
    $english = null;
    $pack    = ['core', '', $version];
    if (is_file($source)) {
        $english = readTexts((string) file_get_contents($source))['texts'][''][$key]['value'] ?? null;
        if (null === $english) {
            return $bad('English does not have this text, or calculates it');
        }
    } else {
        // A module with a pack of its own: only texts that the pack already has.
        $moduleVersion = $item['module_version'] ?? '';
        $folder        = "$repository/modules/$module/$moduleVersion";
        if ('' === $module || !is_string($moduleVersion) || 1 !== preg_match('/^\d[A-Za-z0-9.-]*$/D', $moduleVersion) || !is_dir($folder)) {
            return $bad('this repository does not have this file, or not this version of the module');
        }
        $pack = ['modules', $module, $moduleVersion];
    }
    $files = targets($folder, $code, $language, $module, $file);
    if ([] === $files) {
        return $bad('this repository does not have this file');
    }
    $target = $group = null;
    foreach ($files as $path => $name) {
        if (isset(readTexts((string) file_get_contents($path))['texts'][$name][$key])) {
            [$target, $group] = [$path, $name];
            break;
        }
    }
    $new = null === $target;
    if ($new) {
        if (null === $english) {
            return $bad('the pack of this module does not have this text');
        }
        $target = (string) array_key_first($files);
        $group  = $files[$target];
    }
    $code    = (string) file_get_contents($target);
    $content = readTexts($code);
    $entry   = $content['texts'][$group][$key] ?? null;
    $current = $entry['value'] ?? null;
    if (!$new && null === $current) {
        return $bad('the language file calculates this text; it needs a change by hand');
    }
    $problem = problem($text, $english ?? (string) $current, $current);
    if (null !== $problem) {
        return $bad($problem, $current);
    }
    $text = typographic($text, $english ?? (string) $current, $current);
    if ($text === $current) {
        return ['state' => 'known', 'note' => 'the pack already has this text', 'current' => $current];
    }
    if (!$new) {
        $code = substr_replace($code, quote($text), $entry['start'], $entry['length']);
    } elseif (isset($content['ends'][$group])) {
        $end    = $content['ends'][$group];
        $before = rtrim(substr($code, 0, $end));
        $space  = '' === $group ? '    ' : '        ';
        $code   = $before . (in_array(substr($before, -1), [',', '['], true) ? '' : ',') . "\n$space" . quote($key) . ' => ' . quote($text) . ",\n"
            . ('' === $group ? '' : '    ') . substr($code, $end);
    } elseif ('' === $group && 1 !== preg_match('/^\s*return\b/m', $code)) {
        $close = strrpos($code, '?>');
        $close = false === $close ? strlen($code) : $close;
        $code  = rtrim(substr($code, 0, $close)) . "\ndefine(" . quote($key) . ', ' . quote($text) . ");\n" . substr($code, $close);
    } else {
        return $bad('the file has no group for this text; it needs a change by hand');
    }
    try {
        token_get_all($code, TOKEN_PARSE);
    } catch (ParseError) {
        return $bad('the changed file would not work', $current);
    }
    if ($text !== (readTexts($code)['texts'][$group][$key]['value'] ?? null)) {
        return $bad('the changed file would not contain the text', $current);
    }
    file_put_contents($target, $code);
    $notes = [];
    if (null !== $english && is_string($item['english'] ?? null) && $item['english'] !== $english) {
        $notes[] = 'the English text of the site was different: ' . shown($item['english']);
    }
    if (null !== $current && is_string($item['before'] ?? null) && $item['before'] !== $current) {
        $notes[] = 'the site had another version of this text: ' . shown($item['before']);
    }

    return ['state' => $new ? 'added' : 'changed', 'note' => implode('; ', $notes), 'current' => $current, 'text' => $text, 'pack' => $pack];
}

/**
 * Raises the revision of the changed packs in manifest.json. Without it, sites are not offered the new pack.
 *
 * Only the number changes, so that two pull requests of the same time fit together.
 *
 * @param list<array{string, string, string}> $packs type, component and version; the core has no component
 */
function raiseRevisions(string $repository, array $packs): void
{
    $path = "$repository/manifest.json";
    $json = (string) file_get_contents($path);
    foreach (array_unique($packs, SORT_REGULAR) as [$type, $component, $version]) {
        $data  = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $entry = 'core' === $type ? $data['core'][$version] ?? null : $data['modules'][$component][$version] ?? null;
        if (!is_array($entry)) {
            throw new RuntimeException('manifest.json does not have this pack. Its revision needs a change by hand.');
        }
        // The entry in the file: its keys are searched one after the other, so that nothing else changes.
        $position = 0;
        foreach ('core' === $type ? ['core', $version] : ['modules', $component, $version] as $key) {
            $position = strpos($json, json_encode($key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ': {', $position);
            if (false === $position) {
                throw new RuntimeException('manifest.json has an unknown form. Its revision needs a change by hand.');
            }
        }
        $start = strpos($json, '{', $position) + 1;
        $old   = (int) ($entry['revision'] ?? 1);
        $new   = isset($entry['revision'])
            ? substr($json, 0, $start) . preg_replace('/"revision":\s*\d+/', '"revision": ' . ($old + 1), substr($json, $start), 1)
            : substr($json, 0, $start) . "\n      " . ('core' === $type ? '' : '  ') . '"revision": ' . ($old + 1) . ',' . substr($json, $start);
        // Everything but this number must be as before.
        $expected = $data;
        if ('core' === $type) {
            $expected['core'][$version]['revision'] = $old + 1;
        } else {
            $expected['modules'][$component][$version]['revision'] = $old + 1;
        }
        if (json_decode($new, true) != $expected) {
            throw new RuntimeException('manifest.json has an unknown form. Its revision needs a change by hand.');
        }
        $json = $new;
    }
    file_put_contents($path, $json);
}

/** Names of people who want to be named. */
function contributor(mixed $name, string $repository): string
{
    if (!is_string($name) || '' === trim($name)) {
        return '';
    }
    $name = trim((string) preg_replace('/\s+/u', ' ', $name));
    if (1 !== preg_match("/^[\\p{L}\\p{M}\\p{N}][\\p{L}\\p{M}\\p{N} .'_-]{1,59}$/uD", $name) || [] !== addressesOf($name)) {
        return "The name was left out: it contains signs that are not allowed.\n\n";
    }
    $path = "$repository/CONTRIBUTORS.md";
    $list = is_file($path) ? (string) file_get_contents($path) : "# Contributors\n\nPeople who sent corrections and want to be named here. Thank you!\n\n";
    $line = '- ' . strtr($name, ['_' => '\\_']);
    if (!in_array($line, explode("\n", $list), true)) {
        file_put_contents($path, rtrim($list) . ("\n" === substr($list, -2, 1) ? "\n\n" : "\n") . $line . "\n");
    }

    return 'Contributor: ' . shown($name) . "\n\n";
}

/** @return string Markdown */
function report(string $reference, string $repository, string $body): string
{
    $data     = message($body);
    $manifest = json_decode((string) file_get_contents("$repository/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    $language = (string) $manifest['language'];
    if ($language !== ($data['language'] ?? null)) {
        throw new RuntimeException("These corrections are not for this language. This is the repository of $language.");
    }
    if (!is_string($data['xoops'] ?? null) || 1 !== preg_match('/^(\d+\.\d+\.\d+)(?![\d.])/', $data['xoops'], $version) || !is_dir("$repository/core/$version[1]/htdocs")) {
        throw new RuntimeException('This repository has no language pack for this version of XOOPS.');
    }
    $rows   = '';
    $packs  = [];
    $number = ['changed' => 0, 'added' => 0, 'known' => 0, 'refused' => 0];
    foreach ($data['texts'] as $item) {
        $item   = is_array($item) ? $item : [];
        $result = correct($item, $reference, $repository, $language, (string) ($manifest['code'] ?? ''), $version[1]);
        ++$number[$result['state']];
        if (isset($result['pack'])) {
            $packs[] = $result['pack'];
        }
        $cell  = static fn (string $name): ?string => is_string($item[$name] ?? null) ? $item[$name] : null;
        $rows .= '| **' . $result['state'] . '**' . ('' === $result['note'] ? '' : ': ' . $result['note'])
            . ' | ' . shown(implode(' / ', array_filter([$cell('module'), $cell('file'), $cell('key')])))
            . ' | ' . shown($cell('english')) . ' | ' . shown($result['current']) . ' | ' . shown($result['text'] ?? $cell('text')) . " |\n";
    }
    $changes = $number['changed'] + $number['added'];
    $note    = '';
    try {
        raiseRevisions($repository, $packs);
    } catch (RuntimeException $exception) {
        $note = '**' . $exception->getMessage() . "**\n\n"; // the texts are still good
    }

    return "Language pack: $language, XOOPS $version[1]. "
        . "Changed: {$number['changed']}, added: {$number['added']}, already there: {$number['known']}, refused: {$number['refused']}.\n\n"
        . (true === ($data['machine'] ?? false) ? "**The sender says that some of these texts come from a machine translation.**\n\n" : '')
        . $note
        . ($changes > 0 ? contributor($data['contributor'] ?? null, $repository) : '')
        . "| Result | Text | English | Before | New |\n|---|---|---|---|---|\n" . $rows;
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (5 !== $argc) {
        fwrite(STDERR, "Usage: php apply_corrections.php <english-Reference> <language repository> <message> <report>\n");
        exit(2);
    }
    try {
        file_put_contents($argv[4], report(rtrim($argv[1], '/\\'), rtrim($argv[2], '/\\'), (string) file_get_contents($argv[3])));
    } catch (RuntimeException $exception) {
        file_put_contents($argv[4], $exception->getMessage() . "\n");
        exit(1);
    }
}

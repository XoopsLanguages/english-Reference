<?php

declare(strict_types=1);

/*
 * Shared by verify_libraries.php and verify_modules.php.
 */

/** @return array<string, string> the constants one language file defines */
function constantsOf(string $file): array
{
    $code = '$before = get_defined_constants(true)["user"] ?? [];'
        . 'ob_start(); include $argv[1]; ob_end_clean();'
        . 'echo json_encode((object) array_diff_key(get_defined_constants(true)["user"] ?? [], $before));';
    $process = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=', '-r', $code, '--', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('does not load');
    }

    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

/** Unnumbered placeholders must keep their order; numbered ones may move. */
function placeholders(string $text): array
{
    preg_match_all('/%(\d+\$)?[sdu]/', $text, $matches, PREG_SET_ORDER);
    $plain = $numbered = [];
    foreach ($matches as $hit) {
        isset($hit[1]) && $hit[1] !== '' ? $numbered[] = $hit[0] : $plain[] = $hit[0];
    }
    sort($numbered);

    return [$plain, $numbered];
}

/**
 * Writes the English files below $path, as they were at the tag, below $target.
 * Later changes on master therefore can't block the release of another language.
 */
function extractTagged(string $reference, string $tag, string $path, string $target): bool
{
    $git = 'git -C ' . escapeshellarg($reference) . ' ';
    exec($git . 'ls-tree -r --name-only ' . escapeshellarg("refs/tags/$tag") . ' -- ' . escapeshellarg($path) . ' 2>&1', $paths, $status);
    if ($status !== 0 || $paths === []) {
        return false;
    }
    foreach ($paths as $name) {
        $content = shell_exec($git . 'show ' . escapeshellarg("refs/tags/$tag:$name"));
        $file = "$target/$name";
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0o777, true)) {
            return false;
        }
        file_put_contents($file, (string) $content);
    }

    return true;
}

/** @return list<string> */
function compare(string $englishFile, string $translatedFile): array
{
    $content = (string) file_get_contents($translatedFile);
    if (str_starts_with($content, "\xEF\xBB\xBF") || str_contains($content, "\0") || preg_match('//u', $content) !== 1) {
        return ['is not UTF-8 without BOM'];
    }
    try {
        token_get_all($content, TOKEN_PARSE);
        $english = constantsOf($englishFile);
        $translated = constantsOf($translatedFile);
    } catch (ParseError | RuntimeException | JsonException $error) {
        return [$error->getMessage()];
    }

    $problems = [];
    foreach (array_keys(array_diff_key($english, $translated)) as $name) {
        $problems[] = "lacks $name";
    }
    foreach (array_keys(array_diff_key($translated, $english)) as $name) {
        $problems[] = "has $name, which English does not have";
    }
    foreach (array_intersect_key($translated, $english) as $name => $value) {
        $source = (string) $english[$name];
        $value = (string) $value;
        if (placeholders($source) !== placeholders($value)) {
            $problems[] = "placeholders differ in $name";
        }
        if (str_starts_with($source, ' ') !== str_starts_with($value, ' ') || str_ends_with($source, ' ') !== str_ends_with($value, ' ')) {
            $problems[] = "leading or trailing space differs in $name";
        }
    }

    return $problems;
}

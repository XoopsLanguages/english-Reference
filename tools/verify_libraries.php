<?php

declare(strict_types=1);

/*
 * Checks a language pack's library files against the English ones of that library version,
 * as tagged in english-Reference (<library>-<version>, such as xmf-1.6.0):
 * same files and constants, same %s/%d order, same leading and trailing space,
 * UTF-8 without BOM, valid PHP.
 *
 *   php tools/verify_libraries.php <english-Reference folder> <language pack folder> [...]
 *
 * The release workflow of every language repository runs this before it packs the libraries.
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

/** @return array<string, string> relative name => path, of the PHP files below language/<name>/ */
function languageFiles(string $versionFolder): array
{
    $files = [];
    foreach (glob("$versionFolder/htdocs/language/*", GLOB_ONLYDIR) ?: [] as $folder) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($folder) + 1))] = $file->getPathname();
            }
        }
    }

    return $files;
}

/**
 * Writes the English files of one library version, as they were at its tag, below $target.
 * Later changes on master therefore can't block the release of another language.
 */
function extractTagged(string $reference, string $library, string $version, string $target): bool
{
    $git = 'git -C ' . escapeshellarg($reference) . ' ';
    $spec = "$library-$version";
    exec($git . 'ls-tree -r --name-only ' . escapeshellarg("refs/tags/$spec") . ' -- ' . escapeshellarg("libraries/$library/$version") . ' 2>&1', $paths, $status);
    if ($status !== 0 || $paths === []) {
        return false;
    }
    foreach ($paths as $path) {
        $content = shell_exec($git . 'show ' . escapeshellarg("refs/tags/$spec:$path"));
        $file = "$target/$path";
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

if ($argc < 3) {
    fwrite(STDERR, "Usage: php verify_libraries.php <english-Reference folder> <language pack folder> [...]\n");
    exit(2);
}
$reference = rtrim($argv[1], '/\\');
$problems = [];
$checked = 0;
$tagged = sys_get_temp_dir() . '/xoops-english-' . bin2hex(random_bytes(6));
foreach (array_slice($argv, 2) as $pack) {
    $pack = rtrim($pack, '/\\');
    $name = basename((string) realpath($pack));
    foreach (glob("$pack/libraries/*/*", GLOB_ONLYDIR) ?: [] as $versionFolder) {
        $library = basename(dirname($versionFolder)) . '/' . basename($versionFolder);
        if (!extractTagged($reference, basename(dirname($versionFolder)), basename($versionFolder), $tagged)) {
            $problems[] = "$name $library: english-Reference has no tag for these English files";
            continue;
        }
        $english = languageFiles("$tagged/libraries/$library");
        $translated = languageFiles($versionFolder);
        if ($english === []) {
            $problems[] = "$name $library: no English files";
            continue;
        }
        foreach (array_keys(array_diff_key($english, $translated) + array_diff_key($translated, $english)) as $file) {
            $problems[] = "$name $library $file: " . (isset($english[$file]) ? 'is missing' : 'is not in English');
        }
        foreach (array_intersect_key($translated, $english) as $file => $path) {
            $checked++;
            foreach (compare($english[$file], $path) as $problem) {
                $problems[] = "$name $library $file: $problem";
            }
        }
    }
}
foreach ($problems as $problem) {
    echo "::error::$problem\n";
}
echo "$checked library files checked, ", count($problems), " problems\n";
exit($problems === [] ? 0 : 1);

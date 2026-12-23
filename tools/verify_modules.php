<?php

declare(strict_types=1);

/*
 * Checks module translations against the English files in english-Reference
 * (modules/<module>/<version>/language/english): same files and constants, same %s/%d order,
 * same leading and trailing space, UTF-8 without BOM, valid PHP. index.php is not checked.
 *
 *   php tools/verify_modules.php <english-Reference> <language pack> [...]
 *   php tools/verify_modules.php --current <english-Reference> <language pack> [...]
 *   php tools/verify_modules.php --module=pttnews/1.4.1 <english-Reference> <module folder>
 *
 * By default the English files are read at the tag <module>-<version>, and a module without
 * such a tag is skipped. This is what the release workflow runs.
 * --current reads the English files as they are now, to list what a new English text leaves open.
 * --module (implies --current) checks every language folder of one module, wherever it is.
 */

require __DIR__ . '/language_checks.php';

/** @return array<string, string> file name => path */
function moduleFiles(string $folder): array
{
    $files = [];
    foreach (glob("$folder/*.php") ?: [] as $path) {
        if (basename($path) !== 'index.php') {
            $files[basename($path)] = $path;
        }
    }

    return $files;
}

$arguments = array_slice($argv, 1);
$current = false;
$single = null;
while ($arguments !== [] && str_starts_with($arguments[0], '--')) {
    $option = array_shift($arguments);
    if ($option === '--current') {
        $current = true;
    } elseif (str_starts_with($option, '--module=')) {
        $single = substr($option, 9);
        $current = true;
    }
}
if (count($arguments) < 2) {
    fwrite(STDERR, "Usage: php verify_modules.php [--current | --module=name/version] <english-Reference> <folder> [...]\n");
    exit(2);
}
$reference = rtrim((string) array_shift($arguments), '/\\');

/** @var list<array{string, string, string}> $units label, module/version, translated language folder */
$units = [];
foreach ($arguments as $target) {
    $target = rtrim($target, '/\\');
    $pattern = $single === null ? "$target/modules/*/*/language/*" : "$target/language/*";
    foreach (glob($pattern, GLOB_ONLYDIR) ?: [] as $folder) {
        $language = basename($folder);
        if ($language === 'english') {
            continue;
        }
        $module = $single ?? basename(dirname($folder, 3)) . '/' . basename(dirname($folder, 2));
        $units[] = ["$language $module", $module, $folder];
    }
}

$problems = [];
$skipped = [];
$checked = 0;
$tagged = sys_get_temp_dir() . '/xoops-english-' . bin2hex(random_bytes(6));
foreach ($units as [$label, $module, $folder]) {
    $path = "modules/$module/language/english";
    if ($current) {
        $englishFolder = "$reference/$path";
    } else {
        $englishFolder = extractTagged($reference, str_replace('/', '-', $module), $path, $tagged) ? "$tagged/$path" : '';
    }
    $english = $englishFolder === '' ? [] : moduleFiles($englishFolder);
    if ($english === []) {
        $skipped[$module] = true;
        continue;
    }
    $translated = moduleFiles($folder);
    foreach (array_keys(array_diff_key($english, $translated) + array_diff_key($translated, $english)) as $file) {
        $problems[] = "$label $file: " . (isset($english[$file]) ? 'is missing' : 'is not in English');
    }
    foreach (array_intersect_key($translated, $english) as $file => $translatedFile) {
        $checked++;
        foreach (compare($english[$file], $translatedFile) as $problem) {
            $problems[] = "$label $file: $problem";
        }
    }
}
foreach (array_keys($skipped) as $module) {
    echo "No English reference for $module; not checked.\n";
}
foreach ($problems as $problem) {
    echo "::error::$problem\n";
}
echo "$checked module files checked, ", count($problems), " problems\n";
exit($problems === [] ? 0 : 1);

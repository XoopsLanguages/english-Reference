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

require __DIR__ . '/language_checks.php';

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
        if (!extractTagged($reference, str_replace('/', '-', $library), "libraries/$library", $tagged)) {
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

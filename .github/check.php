<?php

declare(strict_types=1);

/**
 * Checks this package the way a stranger meets it: through Composer's
 * autoloader and its README.
 *
 *   1. Every class, interface, trait and enum declared in the tree loads
 *      through the autoloader, so its file is where PSR-4 expects it.
 *   2. Every class a file in examples/ imports exists.
 *   3. Every PHP block in a README is a piece of a file in examples/, line for
 *      line but for the indentation, or is valid PHP by itself whose imported
 *      classes exist.
 *   4. Every other block that needs nothing from outside (no live service, no
 *      placeholder variable the reader fills in) runs and finishes without an
 *      error. The rest are listed as skipped, with the reason.
 *
 * Run it from the repository's root after `composer install`:
 *   php .github/check.php
 */

$root = dirname(__DIR__);
$autoload = $root . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Run `composer install` first.\n");
    exit(2);
}
require $autoload;

$failures = [];

// ---- 1. Every declared symbol loads ----------------------------------------

$loaded = 0;
$files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    static fn(SplFileInfo $f): bool => !in_array($f->getFilename(), ['vendor', '.git', '.github', 'words'], true),
));
foreach ($files as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $tokens = token_get_all((string)file_get_contents($file->getPathname()));
    $namespace = '';
    foreach ($tokens as $i => $token) {
        if (!is_array($token)) {
            continue;
        }
        if ($token[0] === T_NAMESPACE) {
            for ($j = $i + 1; isset($tokens[$j]); $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_NAME_QUALIFIED) {
                    $namespace = $tokens[$j][1];
                    break;
                }
                if ($tokens[$j] === ';') {
                    break;
                }
            }
        }
        if (!in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            continue;
        }
        $before = $tokens[$i - 1] ?? null;
        $beforeNonSpace = $tokens[$i - 2] ?? null;
        if (
            (
                $before !== null
                && is_array($before)
                && $before[0] === T_DOUBLE_COLON
            )
            || (
                $before !== null
                && is_array($before)
                && $before[0] === T_WHITESPACE
                && is_array($beforeNonSpace)
                && $beforeNonSpace[0] === T_NEW
            )
        ) {
            continue; // `Foo::class` or `new class`
        }
        for ($j = $i + 1; isset($tokens[$j]); $j++) {
            if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                continue;
            }
            if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                $name = $namespace . '\\' . $tokens[$j][1];
                if (class_exists($name) || interface_exists($name) || trait_exists($name) || enum_exists($name)) {
                    $loaded++;
                } else {
                    $failures[] = "does not load: $name (" . substr($file->getPathname(), strlen($root) + 1) . ')';
                }
            }
            break; // the keyword is a named argument (`interface: Foo::class`), not a declaration
        }
    }
}
echo "Autoload: $loaded symbols load.\n";

// ---- 2 to 4. The examples --------------------------------------------------

/** @return list<string> what the code imports and PHP does not find */
$missingImports = static function (string $code): array {
    preg_match_all('/^use (?!function |const )([A-Za-z0-9_\\\\]+)(?: as \w+)?;/m', $code, $uses);
    return array_values(array_filter(
        $uses[1],
        static fn(string $symbol): bool => (
            !class_exists($symbol)
            && !interface_exists($symbol)
            && !trait_exists($symbol)
            && !enum_exists($symbol)
        ),
    ));
};

/** The code's lines without their indentation, so that a piece of a file is found in it. */
$lines = static fn(string $code): string => "\n" . preg_replace('/^[ \t]+/m', '', trim($code)) . "\n";

$exampleFiles = [];
foreach (glob($root . '/examples/*.php') ?: [] as $file) {
    $code = (string)file_get_contents($file);
    $exampleFiles[] = $lines($code);
    foreach ($missingImports($code) as $symbol) {
        $failures[] = 'examples/' . basename($file) . ": imports $symbol, which does not exist";
    }
}

/** What a block needs from outside, found by its text. */
const LIVE_SERVICE = '/\b(ZanCurl|ZanDns|ZanWebSocket|ZanAuthClient|ZanAuthMachineClient|ZanAuthCustomerArea|ZanKmsClient|RedisCache|MemcachedCache)\b|\$_(GET|POST|SERVER|COOKIE|SESSION)\b|ZanHtml2Pdf::(render|fromHtml)|->render\(/';

$counts = ['run' => 0, 'skipped' => 0, 'pieces' => 0];
$readmes = [$root . '/README.md'];
sort($readmes);
foreach ($readmes as $readme) {
    $package = basename($root);
    preg_match_all('/```php\n(.*?)```/s', (string)file_get_contents($readme), $found);
    foreach ($found[1] as $n => $block) {
        $label = "README example " . ($n + 1);
        if (array_any($exampleFiles, static fn(string $file): bool => str_contains($file, $lines($block)))) {
            $counts['pieces']++;
            continue;
        }
        $code = preg_replace('/^\s*<\?php\s*/', '', trim($block));
        $strict = preg_match('/^declare\(strict_types=1\);\s*/', $code) === 1;
        $code = preg_replace('/^declare\(strict_types=1\);\s*/', '', $code);
        $script = "<?php\ndeclare(strict_types=1);\nrequire " . var_export($autoload, true) . ";\n" . $code . "\n";

        $tmp = tempnam(sys_get_temp_dir(), 'zv');
        file_put_contents($tmp, $script);

        exec(PHP_BINARY . ' -l ' . escapeshellarg($tmp) . ' 2>&1', $lintOutput, $lintStatus);
        $lintOutput = [];
        if ($lintStatus !== 0) {
            $failures[] = "$label: not valid PHP";
            unlink($tmp);
            continue;
        }

        foreach ($missingImports($code) as $symbol) {
            $failures[] = "$label: imports $symbol, which does not exist";
        }

        if (preg_match(LIVE_SERVICE, $code) === 1) {
            echo "  skipped  $label (needs a live service)\n";
            $counts['skipped']++;
            unlink($tmp);
            continue;
        }

        $output = [];
        exec(
            'timeout 20 '
                . PHP_BINARY
                . ' -d display_errors=stderr -d error_reporting=-1 '
                . escapeshellarg($tmp)
                . ' 2>&1',
            $output,
            $status,
        );
        $text = implode("\n", $output);
        unlink($tmp);
        if ($status === 0 && !str_contains($text, 'Warning: Undefined variable')) {
            echo "  ran      $label\n";
            $counts['run']++;
        } elseif (str_contains($text, 'Undefined variable')) {
            echo "  skipped  $label (a placeholder variable the reader fills in)\n";
            $counts['skipped']++;
        } else {
            $failures[] = "$label: " . substr(str_replace("\n", ' | ', $text), 0, 300);
        }
    }
}
echo "README examples: {$counts['run']} ran, {$counts['skipped']} skipped, {$counts['pieces']} are in examples/.\n";

if ($failures !== []) {
    echo "\nFAILED:\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}
echo "All checks passed.\n";

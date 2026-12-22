<?php

declare(strict_types=1);

/**
 * Prints each failed or errored test of a PHPUnit JUnit report as a GitHub Actions error annotation, so CI
 * failures can be read from the check run without access to the raw log. Usage: php scripts/junit-annotations.php junit.xml
 */

$path = $argv[1] ?? '';
if (!is_file($path)) {
    fwrite(STDERR, "JUnit report not found.\n");
    exit(0);
}
$xml = simplexml_load_file($path);
if ($xml === false) {
    fwrite(STDERR, "JUnit report is not valid XML.\n");
    exit(0);
}

$printed = 0;
foreach ($xml->xpath('//testcase') ?: [] as $case) {
    foreach (['failure', 'error', 'skipped'] as $kind) {
        foreach ($case->{$kind} as $problem) {
            $text = trim((string) $problem);
            $text = str_replace(["%", "\r", "\n"], ['%25', '', '%0A'], substr($text, 0, 1500));
            echo '::error title=', $kind, ' ', (string) $case['class'], '::', (string) $case['name'], '%0A', $text, "\n";
            if (++$printed >= 40) {
                exit(0);
            }
        }
    }
}

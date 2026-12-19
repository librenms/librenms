#!/usr/bin/env php
<?php

/**
 * Fail when a phpstan baseline gains entries compared to an older copy.
 * Counts are summed per message, so moving code between files still passes.
 *
 * Usage: phpstan-baseline-guard.php <old-baseline> <new-baseline>
 */
[$script, $oldFile, $newFile] = $_SERVER['argv'] + [null, null, null];
if ($oldFile === null || $newFile === null) {
    fwrite(STDERR, "Usage: $script <old-baseline> <new-baseline>\n");
    exit(2);
}

/**
 * @return array<string, int>
 */
function baselineTotals(string $file): array
{
    $content = file_get_contents($file);
    if ($content === false) {
        fwrite(STDERR, "Unable to read $file\n");
        exit(2);
    }

    preg_match_all("/message: '''\s*(.*?)\s*'''.*?count: (\d+)/s", $content, $matches, PREG_SET_ORDER);
    preg_match_all("/message: '(#[^\n]*)'\n.*?count: (\d+)/s", $content, $single, PREG_SET_ORDER);

    $totals = [];
    foreach ([...$matches, ...$single] as [, $message, $count]) {
        $message = preg_replace('/\s+/', ' ', $message);
        $totals[$message] = ($totals[$message] ?? 0) + (int) $count;
    }

    return $totals;
}

$old = baselineTotals($oldFile);
$new = baselineTotals($newFile);
$failed = false;

foreach ($new as $message => $count) {
    $before = $old[$message] ?? 0;
    if ($count > $before) {
        echo "::error file=$newFile::Baseline grew ($before -> $count) for $message. Fix the code instead of adding to the baseline.\n";
        $failed = true;
    }
}

exit($failed ? 1 : 0);

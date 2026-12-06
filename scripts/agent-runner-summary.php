<?php

declare(strict_types=1);

/**
 * Keep the agent's final report only. Never substitute raw CLI output for it.
 */
function summarizeExecution(string $stdout, string $stderr, int $exitCode): string
{
    $marker = '## Work Log Report';
    $pos = strrpos($stdout, $marker);
    $summary = $pos === false
        ? 'No Work Log Report was returned.'
        : trim(substr($stdout, $pos));
    $summary = mb_substr($summary, 0, 4000);

    if ($exitCode !== 0 && trim($stderr) !== '') {
        // The final diagnostic is useful; the full stderr stream is not.
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $stderr) ?: [])));
        $diagnostic = mb_substr(end($lines) ?: '', 0, 500);
        if ($diagnostic !== '') {
            $summary .= "\nError: {$diagnostic}";
        }
    }
    return $summary;
}


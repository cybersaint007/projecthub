<?php

declare(strict_types=1);

/**
 * Format the final answer, including reports that use the earlier bundle headings.
 *
 * @return array{summary: string, declared_complete: bool}
 */
function summarizeExecution(string $answer, ?string $recovery = null): array
{
    $declaredComplete = (bool) preg_match('/^COMPLETION:[ \t]*COMPLETE\s*\z/mi', $answer);
    $answer = preg_replace('/^COMPLETION:[ \t]*(?:COMPLETE|INCOMPLETE)\s*\z/mi', '', $answer);

    $parts = preg_split('/^#{1,6}[ \t]+(.+?)[ \t]*\r?$/m', $answer, -1, PREG_SPLIT_DELIM_CAPTURE);
    $sections = [];
    for ($i = 1; $i < count($parts); $i += 2) {
        $heading = strtolower(trim($parts[$i]));
        if (in_array($heading, ['work log report', 'work log report (required)'], true)) {
            $sections = [];
            continue;
        }

        $body = trim($parts[$i + 1]);
        if ($body !== '' && in_array($heading, ['what was done', 'next steps', 'manual verification', 'notes'], true)) {
            $sections[$heading] = $body;
        }
    }

    $done = $sections['what was done'] ?? 'The agent did not report what it changed or verified.';
    $next = $sections['next steps'] ?? '';
    foreach (['manual verification' => 'Reviewer checks', 'notes' => 'Notes'] as $heading => $label) {
        if (isset($sections[$heading])) {
            $next .= "\n\n{$label}\n{$sections[$heading]}";
        }
    }

    if ($recovery !== null) {
        $next = "{$recovery}\n\n{$next}";
    }

    $next = trim($next) ?: 'Review the agent session to confirm the work and identify any follow-up.';
    $done = mb_strimwidth($done, 0, 2300, '…', 'UTF-8');
    $next = mb_strimwidth($next, 0, 1600, '…', 'UTF-8');

    return [
        'summary' => "What was done\n{$done}\n\nNext steps\n{$next}",
        'declared_complete' => $declaredComplete,
    ];
}

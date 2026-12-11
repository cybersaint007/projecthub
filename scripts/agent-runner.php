#!/usr/bin/env php
<?php

/**
 * ProjectHub Agent Runner
 *
 * Polls the ProjectHub Agent API for tasks, executes them via the selected agent CLI,
 * and records one concise result for each execution.
 *
 * Usage:
 *   php scripts/agent-runner.php [--dry-run] [--once]
 *
 * Configuration via environment variables or a local agent-runner.env file.
 * See scripts/agent-runner.example.env for all options.
 */

declare(strict_types=1);

require_once __DIR__ . '/agent-runner-summary.php';

// ─── Bootstrap ───────────────────────────────────────────────────────────────

define('RUNNER_VERSION', '1.0.0');
define('RUNNER_START', microtime(true));

// Load .env file from cwd or script directory (agent-runner.env takes priority over .env)
foreach ([getcwd() . '/agent-runner.env', __DIR__ . '/agent-runner.env', getcwd() . '/.env'] as $envFile) {
    if (file_exists($envFile)) {
        loadEnvFile($envFile);
        break;
    }
}

// ─── CLI Argument Parsing ─────────────────────────────────────────────────────

$dryRun = in_array('--dry-run', $argv, true) || getEnvBool('AGENT_DRY_RUN');
$runOnce = in_array('--once', $argv, true);

// ─── Configuration ────────────────────────────────────────────────────────────

$config = [
    'api_base'       => rtrim(requireEnv('AGENT_API_BASE'), '/'),
    'token'          => requireEnv('AGENT_TOKEN'),
    'project_id'     => requireEnv('AGENT_PROJECT_ID'),
    'agent_type'     => getenv('AGENT_TYPE')      ?: 'claude_code',
    'epic_id'        => getenv('AGENT_EPIC_ID')   ?: null,
    'worker_id'      => getenv('AGENT_WORKER_ID') ?: gethostname(),
    'repo_path'      => getenv('AGENT_REPO_PATH') ?: getcwd(),
    'poll_interval'       => (int)(getenv('AGENT_POLL_INTERVAL') ?: 30),
    'rate_limit_cooldown' => (int)(getenv('AGENT_RATE_LIMIT_COOLDOWN') ?: 300),
    'dry_run'             => $dryRun,
    // Extra flags appended to the selected CLI invocation (space-separated)
    'claude_flags'        => getenv('AGENT_CLAUDE_FLAGS') ?: '--dangerously-skip-permissions',
    'codex_flags'         => getenv('AGENT_CODEX_FLAGS') ?: '--approve-for-me',
];

$agentCommands = [
    'claude_code' => 'claude',
    'codex'       => 'codex',
];
if (!isset($agentCommands[$config['agent_type']])) {
    fatal("Unsupported AGENT_TYPE: {$config['agent_type']}. Supported types: " . implode(', ', array_keys($agentCommands)));
}

// Validate repo path
if (!is_dir($config['repo_path'])) {
    fatal("AGENT_REPO_PATH does not exist: {$config['repo_path']}");
}

// ─── Locate the selected agent binary ────────────────────────────────────────

$agentCommand = $agentCommands[$config['agent_type']];
$agentBin = trim((string)shell_exec('command -v ' . escapeshellarg($agentCommand) . ' 2>/dev/null'));
if ($agentBin === '') {
    fatal("{$agentCommand} CLI not found in PATH.");
}

// ─── Signal Handling ──────────────────────────────────────────────────────────

$interrupted = false;
$inTask      = false;

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $signalHandler = static function (int $sig) use (&$interrupted, &$inTask): void {
        $name = $sig === SIGTERM ? 'SIGTERM' : 'SIGINT';
        if ($inTask) {
            log_msg("Received {$name} — will exit after current task finishes.");
        } else {
            log_msg("Received {$name} — shutting down.");
        }
        $interrupted = true;
    };
    pcntl_signal(SIGINT,  $signalHandler);
    pcntl_signal(SIGTERM, $signalHandler);
} else {
    log_msg("Warning: pcntl extension not available — graceful shutdown on SIGINT/SIGTERM disabled.");
}

// ─── Resolve Project Name ─────────────────────────────────────────────────────

$projectInfoUrl = "{$config['api_base']}/api/agent/projects/{$config['project_id']}";
$projectInfoResp = apiRequest('GET', $projectInfoUrl, $config);
$projectLabel = $projectInfoResp['code'] === 200 && !empty($projectInfoResp['data']['name'])
    ? "{$projectInfoResp['data']['name']} (#{$config['project_id']})"
    : "#{$config['project_id']}";

// ─── Startup Banner ───────────────────────────────────────────────────────────

log_msg("ProjectHub Agent Runner v" . RUNNER_VERSION);
log_msg("Worker:    {$config['worker_id']}");
log_msg("Project:   {$projectLabel}");
log_msg("Epic:      " . ($config['epic_id'] ?? 'all'));
log_msg("Agent:     {$config['agent_type']}");
log_msg("Repo:      {$config['repo_path']}");
log_msg("API:       {$config['api_base']}");
log_msg("Dry-run:   " . ($config['dry_run'] ? 'YES' : 'no'));
log_msg("Once:      " . ($runOnce ? 'YES' : 'no'));
log_msg("CLI:       {$agentBin}");
log_msg(str_repeat('-', 60));

// ─── Main Loop ────────────────────────────────────────────────────────────────

while (true) {
    if ($interrupted) {
        log_msg("Shutdown requested. Exiting.");
        exit(0);
    }

    // ── Step 1: Poll for the next task ────────────────────────────────────────
    $nextUrl = sprintf(
        '%s/api/agent/projects/%s/tasks/next?worker_id=%s&agent_type=%s',
        $config['api_base'],
        urlencode($config['project_id']),
        urlencode($config['worker_id']),
        urlencode($config['agent_type'])
    );

    if ($config['epic_id']) {
        $nextUrl .= '&epic_id=' . urlencode($config['epic_id']);
    }

    $nextResp = apiRequest('GET', $nextUrl, $config);

    if ($nextResp['error']) {
        log_msg("ERROR: Network error polling for task: {$nextResp['error']}");
        sleep($config['poll_interval']);
        continue;
    }

    if ($nextResp['code'] !== 200) {
        $errMsg = $nextResp['data']['message'] ?? $nextResp['data']['error'] ?? null;
        $errDetail = '';
        if (isset($nextResp['data']['errors']) && is_array($nextResp['data']['errors'])) {
            $parts = [];
            foreach ($nextResp['data']['errors'] as $field => $msgs) {
                $parts[] = $field . ': ' . (is_array($msgs) ? implode(', ', $msgs) : $msgs);
            }
            $errDetail = ' — ' . implode('; ', $parts);
        }
        $display = $errMsg ? "{$errMsg}{$errDetail}" : $nextResp['body'];
        log_msg("ERROR: Unexpected response from /tasks/next (HTTP {$nextResp['code']}): {$display}");
        sleep($config['poll_interval']);
        continue;
    }

    // Show any warnings returned with the 200 response
    if (!empty($nextResp['data']['warnings'])) {
        $warnings = $nextResp['data']['warnings'];
        if (is_array($warnings)) {
            foreach ($warnings as $warning) {
                log_msg("WARNING: {$warning}");
            }
        } else {
            log_msg("WARNING: {$warnings}");
        }
    }

    $task = $nextResp['data']['task'] ?? null;

    if ($task === null) {
        log_msg("No tasks available. Sleeping {$config['poll_interval']}s…");
        sleep($config['poll_interval']);
        continue;
    }

    $epicPrefix = !empty($task['epic_title']) ? "[{$task['epic_title']}] " : '';
    log_msg("Found task #{$task['id']}: {$epicPrefix}{$task['title']} (status: {$task['status']})");

    // ── Dry-run: show task info without claiming ──────────────────────────────
    if ($config['dry_run']) {
        log_msg("DRY-RUN: Would claim and execute task #{$task['id']}: {$task['title']} (status: {$task['status']})");
        log_msg("Dry-run complete. Task NOT claimed, NOT executed, NOT moved to InProgress.");

        if ($runOnce) {
            log_msg("--once flag set. Exiting.");
            exit(0);
        }
        sleep(2);
        continue;
    }

    // ── Step 2: Claim the task ────────────────────────────────────────────────
    $claimUrl  = "{$config['api_base']}/api/agent/tasks/{$task['id']}/claim";
    $claimResp = apiRequest('POST', $claimUrl, $config, ['worker_id' => $config['worker_id']]);

    if ($claimResp['error']) {
        log_msg("Network error claiming task #{$task['id']}: {$claimResp['error']}");
        sleep(5);
        continue;
    }

    if ($claimResp['code'] === 409) {
        log_msg("Task #{$task['id']} already claimed by another worker. Backing off 5s…");
        sleep(5);
        continue;
    }

    if ($claimResp['code'] !== 200) {
        log_msg("Failed to claim task #{$task['id']} (HTTP {$claimResp['code']}): {$claimResp['body']}");
        sleep(5);
        continue;
    }

    $leaseToken = $claimResp['data']['lease_token'] ?? null;
    $leasedUntil = $claimResp['data']['leased_until'] ?? null;

    if (!$leaseToken) {
        log_msg("Claim response missing lease_token for task #{$task['id']}. Skipping.");
        sleep(5);
        continue;
    }

    log_msg("Claimed task #{$task['id']} (lease until {$leasedUntil})");

    // ── Step 3: Fetch the bundle ──────────────────────────────────────────────
    $bundleUrl  = "{$config['api_base']}/api/agent/tasks/{$task['id']}/bundle?lease_token=" . urlencode($leaseToken);
    $bundleResp = apiRequest('GET', $bundleUrl, $config);

    if ($bundleResp['error'] || $bundleResp['code'] !== 200) {
        $err = $bundleResp['error'] ?: "HTTP {$bundleResp['code']}: {$bundleResp['body']}";
        log_msg("Failed to fetch bundle for task #{$task['id']}: {$err}");
        // Release back to Ready so it can be retried
        patchStatus($config, $task['id'], $leaseToken, 'Ready');
        sleep(5);
        continue;
    }

    $bundle       = $bundleResp['data'];
    $promptContent = $bundle['prompt']['content'] ?? '';
    $taskTitle     = $bundle['task']['title']   ?? $task['title'];
    $taskId        = $task['id'];

    if (empty($promptContent)) {
        log_msg("Bundle prompt is empty for task #{$taskId}. Releasing.");
        patchStatus($config, $taskId, $leaseToken, 'Ready');
        sleep(5);
        continue;
    }

    // ── Step 4: Mark InProgress ───────────────────────────────────────────────
    $inTask = true;
    $statusResp = patchStatus($config, $taskId, $leaseToken, 'InProgress');
    if (!$statusResp) {
        log_msg("Failed to set task #{$taskId} to InProgress. Releasing.");
        $inTask = false;
        sleep(5);
        continue;
    }

    // ── Step 5: Write prompt to temp file ────────────────────────────────────
    $promptContent .= <<<'MD'


Use the following format for your final Work Log Report. Under `## What was done`, describe the changes actually made and the verification results. Under `## Next steps`, list remaining work, blockers, or specific reviewer checks. If no follow-up is needed, say so explicitly. Put your completion marker (`COMPLETION: COMPLETE` or `COMPLETION: INCOMPLETE`) on the last line by itself.
MD;
    $promptFile = sys_get_temp_dir() . "/ph_task_{$taskId}.md";
    if (file_put_contents($promptFile, $promptContent) === false) {
        log_msg("Failed to write prompt file: {$promptFile}");
        postLog($config, $taskId, $leaseToken, 'error', "What was done\nThe task did not start because the runner could not write the prompt.\n\nNext steps\nCheck the runner's temporary directory and retry the task.");
        patchStatus($config, $taskId, $leaseToken, 'Ready');
        $inTask = false;
        sleep(5);
        continue;
    }

    // ── Step 7: Execute the selected agent CLI ────────────────────────────────
    log_msg("Executing {$agentCommand} on task #{$taskId}…");

    ['exit_code' => $exitCode, 'declared_complete' => $agentDeclaredComplete, 'rate_limited' => $rateLimited, 'reset_at' => $resetAt, 'summary' => $summary] = executeAgentTask(
        agentBin:   $agentBin,
        agentType:  $config['agent_type'],
        repoPath:    $config['repo_path'],
        promptFile:  $promptFile,
        agentFlags: $config['agent_type'] === 'codex' ? $config['codex_flags'] : $config['claude_flags']
    );

    // ── Step 8: Record the result while the lease is valid, then update status ──
    $resultStatus = $exitCode === 0 && $agentDeclaredComplete ? 'Review' : 'Backlog';
    $completion = $agentDeclaredComplete ? 'The agent declared completion.' : 'The agent did not declare completion.';
    postLog(
        $config,
        $taskId,
        $leaseToken,
        $resultStatus === 'Review' ? 'info' : 'error',
        "{$summary}\n\nRun result: {$resultStatus} ({$agentCommand}, exit code {$exitCode}). {$completion}"
    );
    patchStatus($config, $taskId, $leaseToken, $resultStatus);

    if ($exitCode !== 0) {
        log_msg("Task #{$taskId} moved to Backlog (exit code {$exitCode}).");
    } elseif ($agentDeclaredComplete) {
        log_msg("Task #{$taskId} moved to Review.");
    } else {
        log_msg("Task #{$taskId} moved to Backlog (agent did not declare COMPLETION: COMPLETE).");
    }

    // ── Rate-limit cooldown ──────────────────────────────────────────────────
    if ($rateLimited) {
        if ($resetAt !== null) {
            $now = new \DateTimeImmutable('now', $resetAt->getTimezone());
            $waitSeconds = $resetAt->getTimestamp() - $now->getTimestamp();
            if ($waitSeconds > 0) {
                log_msg("Rate/usage limit detected. Sleeping until {$resetAt->format('Y-m-d g:ia T')} ({$waitSeconds}s)…");
                sleep($waitSeconds);
            }
        } else {
            $cooldown = (int)($config['rate_limit_cooldown'] ?? 300);
            log_msg("Rate/usage limit detected (no reset time found). Cooling down for {$cooldown}s…");
            sleep($cooldown);
        }
    }

    // ── Step 9: Clean up ──────────────────────────────────────────────────────
    @unlink($promptFile);
    $inTask = false;

    // Backlog tasks are immediately eligible for the next poll. Stop this
    // worker after an unsuccessful attempt so it cannot reclaim the same task
    // indefinitely without any change to the blocker or input.
    if ($exitCode !== 0 || !$agentDeclaredComplete) {
        log_msg("Task #{$taskId} needs review before retry. Stopping runner.");
        exit(1);
    }

    if ($runOnce || $interrupted) {
        log_msg($interrupted ? "Shutdown requested. Exiting." : "--once flag set. Exiting.");
        exit($exitCode === 0 ? 0 : 1);
    }

    // ── Step 10: Brief pause before next poll ─────────────────────────────────
    sleep(2);
}

// ─── Functions ────────────────────────────────────────────────────────────────

/**
 * Execute the selected CLI and return a concise result without posting its output.
 */
function executeAgentTask(
    string $agentBin,
    string $agentType,
    string $repoPath,
    string $promptFile,
    string $agentFlags
): array {
    // Codex can write the final answer separately from its CLI output. Claude
    // print mode writes the answer to stdout.
    $codex = $agentType === 'codex';
    $answerFile = $codex ? tmpfile() : null;
    $flags = preg_split('/\s+/', trim($agentFlags), -1, PREG_SPLIT_NO_EMPTY);
    $descriptors = [
        0 => ['file', $promptFile, 'r'],  // stdin: our prompt file (no shell quoting issues)
        1 => ['pipe', 'w'],               // stdout
        2 => ['pipe', 'w'],               // stderr
    ];

    if ($answerFile === false) {
        $proc = false;
        $startError = 'The runner could not create a temporary file for the Codex final answer.';
    } else {
        $answerPath = $codex ? stream_get_meta_data($answerFile)['uri'] : null;
        $command = $codex
            ? [$agentBin, 'exec', ...$flags, '--output-last-message', $answerPath, '-']
            : [$agentBin, '--print', ...array_values(array_diff($flags, ['--print']))];
        $proc = proc_open($command, $descriptors, $pipes, $repoPath);
        $startError = "The runner could not start the {$agentType} CLI.";
    }

    if (!is_resource($proc)) {
        return [
            'exit_code' => 1,
            'declared_complete' => false,
            'rate_limited' => false,
            'reset_at' => null,
            'summary' => "What was done\nThe task did not start. {$startError}\n\nNext steps\nCheck the runner setup and retry the task.",
        ];
    }

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdoutBuf      = '';
    $fullStderr     = '';
    $stdoutDone     = false;
    $stderrDone     = false;
    $capturedExit   = null;

    while (!$stdoutDone || !$stderrDone) {
        $readStreams = [];
        if (!$stdoutDone && isset($pipes[1]) && is_resource($pipes[1])) {
            $readStreams[] = $pipes[1];
        }
        if (!$stderrDone && isset($pipes[2]) && is_resource($pipes[2])) {
            $readStreams[] = $pipes[2];
        }

        if (empty($readStreams)) {
            break;
        }

        $write = $except = null;
        $n = stream_select($readStreams, $write, $except, 1, 0);

        if ($n === false) {
            break;
        }

        foreach ($readStreams as $stream) {
            $isStdout = $stream === $pipes[1];
            $chunk = fread($stream, 8192);

            if ($chunk !== false && $chunk !== '') {
                if ($isStdout) {
                    $stdoutBuf .= $chunk;
                } else {
                    $fullStderr .= $chunk;
                }
            }

            if (feof($stream)) {
                if ($isStdout) {
                    fclose($pipes[1]);
                    $stdoutDone = true;
                } else {
                    fclose($pipes[2]);
                    $stderrDone = true;
                }
            }
        }

        // Capture exit code on first detection (proc_get_status exitcode is only
        // accurate on the first call after process exits)
        if ($capturedExit === null) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $capturedExit = $status['exitcode'];
            }
        }
    }

    $procClose = proc_close($proc);

    $exitCode = $capturedExit ?? $procClose;
    $stdoutClean = stripAnsi($stdoutBuf);
    $answer = $stdoutClean;
    if ($codex) {
        $answer = stripAnsi((string) file_get_contents($answerPath));
        fclose($answerFile);
    }

    // Detect rate/usage limit and parse reset time from stderr only when the
    // agent failed. Successful runs may mention rate limits in their output.
    // Expected format: "You've hit your limit · resets 3am (Asia/Taipei)"
    $stderrClean = stripAnsi($fullStderr);
    $rateLimited = false;
    $resetAt = null;

    if ($exitCode !== 0 && preg_match('/resets\s+(\d{1,2}(?::\d{2})?\s*[ap]m)\s*\(([^)]+)\)/i', $stderrClean, $m)) {
        $rateLimited = true;
        try {
            $tz = new \DateTimeZone(str_replace('/', '/', trim($m[2])));
            $resetAt = new \DateTimeImmutable($m[1], $tz);
            // If the parsed time is in the past, it means tomorrow
            if ($resetAt <= new \DateTimeImmutable('now', $tz)) {
                $resetAt = $resetAt->modify('+1 day');
            }
        } catch (\Exception $e) {
            // Timezone parse failed — fall back to fixed cooldown
            $resetAt = null;
        }
    } elseif ($exitCode !== 0 && preg_match('/hit your limit|rate.?limit|usage.?limit|too many requests|429|overloaded/i', $stderrClean)) {
        $rateLimited = true;
    }

    $recovery = null;
    if ($exitCode !== 0) {
        if (preg_match('/^Failed to authenticate: OAuth session expired and could not be refreshed[ \t]*\r?$/mi', $stdoutClean . "\n" . $stderrClean)) {
            $recovery = "The agent's OAuth session expired. Sign in again before retrying.";
        } elseif ($rateLimited) {
            $recovery = 'The agent reached a rate or usage limit. Retry after the cooldown.';
        }
    }

    return [
        'exit_code' => $exitCode,
        'rate_limited' => $rateLimited,
        'reset_at' => $resetAt,
    ] + summarizeExecution($answer, $recovery);
}

/**
 * POST a log entry to the Agent API.
 */
function postLog(array $config, int $taskId, string $leaseToken, string $level, string $message): void
{
    // Laravel's required validation rejects whitespace-only messages.
    if (trim($message) === '') {
        return;
    }

    $url  = "{$config['api_base']}/api/agent/tasks/{$taskId}/logs";
    $resp = apiRequest('POST', $url, $config, [
        'lease_token' => $leaseToken,
        'level'       => $level,
        'message'     => mb_substr($message, 0, 65000), // API max 65535
    ]);

    if ($resp['error'] || $resp['code'] !== 201) {
        // Don't crash — just emit a local warning
        $detail = $resp['error'] ?: ($resp['data']['message'] ?? $resp['data']['error'] ?? $resp['body']);
        if (isset($resp['data']['errors']) && is_array($resp['data']['errors'])) {
            $detail .= ' — ' . json_encode($resp['data']['errors'], JSON_UNESCAPED_UNICODE);
        }
        log_msg("Warning: failed to post log for task #{$taskId} (HTTP {$resp['code']}): {$detail}");
    }
}

/**
 * PATCH task status via the Agent API. Returns true on success.
 */
function patchStatus(array $config, int $taskId, string $leaseToken, string $status): bool
{
    $url  = "{$config['api_base']}/api/agent/tasks/{$taskId}/status";
    $resp = apiRequest('PATCH', $url, $config, [
        'lease_token' => $leaseToken,
        'status'      => $status,
    ]);

    if ($resp['error'] || $resp['code'] !== 200) {
        $detail = $resp['error'] ?: ($resp['data']['message'] ?? $resp['data']['error'] ?? $resp['body']);
        log_msg("Warning: failed to PATCH status={$status} for task #{$taskId} (HTTP {$resp['code']}): {$detail}");
        return false;
    }
    return true;
}

/**
 * Generic HTTP request using curl. No Composer dependencies.
 *
 * @return array{code: int, body: string, data: mixed, error: string}
 */
function apiRequest(string $method, string $url, array $config, ?array $data = null): array
{
    $ch = curl_init();

    $headers = [
        'Authorization: Bearer ' . $config['token'],
        'Accept: application/json',
    ];

    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => true,
    ]);

    $method = strtoupper($method);

    try {
        // CLI output can contain malformed UTF-8. Substituting bad bytes keeps
        // a valid JSON body instead of silently sending an empty POST body.
        $jsonBody = $data !== null
            ? json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
            : '{}';
    } catch (JsonException $e) {
        curl_close($ch);
        return ['code' => 0, 'body' => '', 'data' => null, 'error' => 'JSON encoding failed: ' . $e->getMessage()];
    }

    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
    } elseif ($method === 'PATCH') {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
    }

    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    $body    = (string)curl_exec($ch);
    $code    = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);

    return [
        'code'  => $code,
        'body'  => $body,
        'data'  => json_decode($body, true),
        'error' => $curlErr,
    ];
}

/**
 * Load key=value pairs from an env file into the process environment.
 * Does not override variables already set in the environment.
 */
function loadEnvFile(string $path): void
{
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        $eqPos = strpos($trimmed, '=');
        if ($eqPos === false) {
            continue;
        }

        $key   = trim(substr($trimmed, 0, $eqPos));
        $value = trim(substr($trimmed, $eqPos + 1));

        // Strip surrounding single or double quotes
        if (
            (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))
        ) {
            $value = substr($value, 1, -1);
        }

        // Honour shell inline comments (value # comment), naively strip after ' #'
        if (preg_match('/^(.*?)\s+#/', $value, $m)) {
            $value = $m[1];
        }

        // Don't override environment variables already set
        if (getenv($key) === false) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
        }
    }
}

/**
 * Return an env variable or die with a clear message.
 */
function requireEnv(string $key): string
{
    $val = getenv($key);
    if ($val === false || $val === '') {
        fatal("Required environment variable {$key} is not set.\nSee scripts/agent-runner.example.env for configuration.");
    }
    return $val;
}

/**
 * Return an env variable as a boolean (true/false/1/0/yes/no).
 */
function getEnvBool(string $key): bool
{
    $val = strtolower(trim((string)getenv($key)));
    return in_array($val, ['true', '1', 'yes', 'on'], true);
}

/**
 * Strip ANSI escape sequences from a string.
 */
function stripAnsi(string $text): string
{
    return (string)preg_replace('/\x1B(?:[@-Z\\-_]|\[[0-?]*[ -\/]*[@-~])/', '', $text);
}

/**
 * Emit a timestamped log line to stdout.
 */
function log_msg(string $message): void
{
    $ts = date('Y-m-d H:i:s');
    echo "[{$ts}] {$message}\n";
}

/**
 * Print an error and exit non-zero.
 */
function fatal(string $message): never
{
    $ts = date('Y-m-d H:i:s');
    fwrite(STDERR, "[{$ts}] FATAL: {$message}\n");
    exit(1);
}

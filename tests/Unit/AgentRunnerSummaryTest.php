<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../scripts/agent-runner-summary.php';

class AgentRunnerSummaryTest extends TestCase
{
    public function test_it_keeps_only_the_final_work_log_report(): void
    {
        $stdout = "tool output\n## Work Log Report\nold draft\n## Work Log Report\n### Summary\nDone.\nCOMPLETION: COMPLETE";

        $this->assertSame(
            "## Work Log Report\n### Summary\nDone.\nCOMPLETION: COMPLETE",
            summarizeExecution($stdout, 'diagnostic noise', 0)
        );
    }

    public function test_it_never_uses_raw_output_when_a_report_is_missing(): void
    {
        $this->assertSame(
            'No Work Log Report was returned.',
            summarizeExecution(str_repeat('verbose tool output ', 1000), 'stderr chatter', 0)
        );
    }

    public function test_it_keeps_one_short_diagnostic_on_failure(): void
    {
        $this->assertSame(
            "No Work Log Report was returned.\nError: Rate limit reached",
            summarizeExecution('tool output', "progress\nRate limit reached\n", 1)
        );
    }

    public function test_it_caps_the_stored_report(): void
    {
        $summary = summarizeExecution('## Work Log Report' . str_repeat('x', 20000), '', 0);

        $this->assertSame(4000, mb_strlen($summary));
    }
}

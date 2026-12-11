<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../scripts/agent-runner-summary.php';

class AgentRunnerSummaryTest extends TestCase
{
    public function test_it_keeps_completed_work_and_follow_up_from_the_final_report(): void
    {
        $answer = "## Work Log Report\n## What was done\nOld draft.\n"
            . "## Work Log Report (Required)\n## What was done\nAdded a migration.\n"
            . "## Next steps\nReview the rollback.\nCOMPLETION: COMPLETE";

        $result = summarizeExecution($answer);

        $this->assertTrue($result['declared_complete']);
        $this->assertSame(
            "What was done\nAdded a migration.\n\nNext steps\nReview the rollback.",
            $result['summary']
        );
    }

    public function test_it_accepts_the_bundle_format_without_the_outer_heading(): void
    {
        $answer = "### Summary\r\n#### What was done\r\nAdded tests.\r\n"
            . "### Manual Verification\r\nRun the migration twice.\r\n"
            . "### Notes\r\nMore editions are needed.\r\n### Completion Status\r\nCOMPLETION: COMPLETE\r\n";

        $result = summarizeExecution($answer);

        $this->assertTrue($result['declared_complete']);
        $this->assertSame(
            "What was done\nAdded tests.\n\nNext steps\nReviewer checks\nRun the migration twice.\n\nNotes\nMore editions are needed.",
            $result['summary']
        );
    }

    public function test_it_logs_partial_work_and_uses_the_final_completion_line(): void
    {
        $answer = "An earlier attempt said COMPLETION: COMPLETE\n"
            . "## What was done\nWrote the importer.\n## Next steps\nRun the integration checks.\nCOMPLETION: INCOMPLETE";

        $result = summarizeExecution($answer);

        $this->assertFalse($result['declared_complete']);
        $this->assertSame(
            "What was done\nWrote the importer.\n\nNext steps\nRun the integration checks.",
            $result['summary']
        );
    }

    public function test_it_reports_an_actionable_failure_without_cli_output(): void
    {
        $result = summarizeExecution('Verbose tool output', 'Sign in again before retrying.');

        $this->assertFalse($result['declared_complete']);
        $this->assertSame(
            "What was done\nThe agent did not report what it changed or verified.\n\nNext steps\nSign in again before retrying.",
            $result['summary']
        );
    }

    public function test_it_caps_completed_work_without_cutting_off_next_steps(): void
    {
        $answer = "## What was done\n" . str_repeat('完成', 2000) . "\n## Next steps\nRun the checks.\nCOMPLETION: COMPLETE";

        $result = summarizeExecution($answer);

        $this->assertTrue($result['declared_complete']);
        $this->assertStringContainsString("…\n\nNext steps\nRun the checks.", $result['summary']);
        $this->assertLessThan(4000, mb_strlen($result['summary']));
    }
}

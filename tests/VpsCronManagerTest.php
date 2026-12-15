<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../VpsCronManager.php';

class VpsCronManagerTest extends TestCase
{
    public function testListsCronJobsAndPreservesCommentsAndEnvironmentLinesWhenDeleting(): void
    {
        $crontab = "# managed by admin\r\nMAILTO=ops@example.test\r\n"
            . "*/3 * * * * /usr/bin/php /opt/check.php\r\n"
            . "@reboot /usr/local/bin/start-service\r\n";

        $jobs = VpsCronManager::getJobs($crontab);
        $updated = VpsCronManager::removeJobs($crontab, [$jobs[0]['line_number']]);

        $this->assertSame([3, 4], array_column($jobs, 'line_number'));
        $this->assertSame(
            "# managed by admin\nMAILTO=ops@example.test\n@reboot /usr/local/bin/start-service\n",
            $updated
        );
    }

    public function testRejectsSelectedLinesThatAreNotCronJobs(): void
    {
        $this->expectException(InvalidArgumentException::class);
        VpsCronManager::removeJobs("# comment\nMAILTO=ops@example.test\n", [1]);
    }

    public function testRejectsAJobLineThatNoLongerExists(): void
    {
        $this->expectException(InvalidArgumentException::class);
        VpsCronManager::removeJobs("0 1 * * * /usr/bin/backup\n", [2]);
    }

    public function testDeletingAllJobsPreservesCrontabEnvironmentAndComments(): void
    {
        $crontab = "SHELL=/bin/bash\n# daily jobs\n0 2 * * * /usr/bin/backup\n@reboot /usr/local/bin/start\n";
        $lineNumbers = array_column(VpsCronManager::getJobs($crontab), 'line_number');

        $this->assertSame(
            "SHELL=/bin/bash\n# daily jobs\n",
            VpsCronManager::removeJobs($crontab, $lineNumbers)
        );
    }
}

<?php

declare(strict_types=1);

namespace Ordo\Automation\Test\Mftf\Helper;

use Magento\FunctionalTestingFramework\Helper\Helper;

/**
 * A queued store-wide admin job (Model\BackgroundJob\BackgroundJobState) is not queued again within
 * five minutes of its last run, so a second MFTF test clicking the same "Run now" button shortly
 * after another would only see the "already queued, running or just finished" notice and nothing
 * would run. Tests that need the job to actually run clear its ordo_background_job row first; there
 * is no admin path to do that.
 */
class BackgroundJobTestHelper extends Helper
{
    use DbConnectionTrait;

    public function resetJob(
        string $jobCode
    ): void {
        $statement = $this->resolveDbConnection()->prepare('DELETE FROM ordo_background_job WHERE job_code = :code');
        $statement->execute(['code' => $jobCode]);
    }
}

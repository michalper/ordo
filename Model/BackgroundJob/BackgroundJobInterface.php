<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\BackgroundJob;

/**
 * One store-wide job an admin can ask to run now (BackgroundJobPublisher). Implementations are
 * registered by job code in di.xml (BackgroundJobConsumer's `jobs` argument) and run by the
 * single queue consumer, never inside an HTTP request.
 */
interface BackgroundJobInterface
{
    /**
     * Runs the job.
     *
     * @return string a short, human-readable result shown to the admin, e.g. "Recalculated 42 reorder cycle(s)."
     */
    public function run(): string;
}

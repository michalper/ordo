<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration\Fixture;

use Ordo\Automation\Model\CustomerMapBuilder;

/**
 * Real CustomerMapBuilder that also remembers which customer ids it was asked to load, so a test
 * can prove a cron loads only the customers it actually needs.
 */
class RecordingCustomerMapBuilder extends CustomerMapBuilder
{
    /** @var int[] */
    public array $requestedIds = [];

    /**
     * @inheritDoc
     */
    public function build(array $customerIds): array
    {
        $this->requestedIds = array_merge($this->requestedIds, $customerIds);
        return parent::build($customerIds);
    }
}

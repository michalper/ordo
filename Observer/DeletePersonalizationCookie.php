<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Ordo\Automation\Model\ContentBlock\PersonalizationCookie;

/**
 * customer_logout: removes the logged-in flag SetPersonalizationCookie set.
 */
class DeletePersonalizationCookie implements ObserverInterface
{
    public function __construct(private readonly PersonalizationCookie $personalizationCookie)
    {
    }

    public function execute(EventObserver $observer): void
    {
        $this->personalizationCookie->delete();
    }
}

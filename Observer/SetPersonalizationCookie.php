<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Ordo\Automation\Model\ContentBlock\PersonalizationCookie;

/**
 * customer_login: flags this browser as logged in for content-block-personalize.js (see
 * Model\ContentBlock\PersonalizationCookie).
 */
class SetPersonalizationCookie implements ObserverInterface
{
    public function __construct(private readonly PersonalizationCookie $personalizationCookie)
    {
    }

    public function execute(EventObserver $observer): void
    {
        $this->personalizationCookie->set();
    }
}

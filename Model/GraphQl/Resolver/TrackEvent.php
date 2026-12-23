<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\GraphQl\Resolver;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\GraphQl\CustomerIdResolver;
use Ordo\Automation\Model\Track\VisitorEventRecorder;

/**
 * GraphQL counterpart of Controller\Track\Event - same allowed event types, same
 * truncate-to-255-chars rule, same VisitorEventLogger call. visitorId is a required argument
 * here (see schema.graphqls) rather than read from a request param, but the validation is
 * otherwise identical.
 */
class TrackEvent implements ResolverInterface
{
    public function __construct(
        private readonly VisitorEventRecorder $visitorEventRecorder,
        private readonly CustomerIdResolver $customerIdResolver,
        private readonly Config $config
    ) {
    }

    /**
     * @param array<string, mixed>|null $value
     * @param array{eventType?: ?string, eventKey?: mixed, visitorId?: ?string}|null $args
     * @inheritDoc
     */
    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null
    ) {
        if (!$this->config->isTrackingEnabled()) {
            return ['ok' => false, 'reason' => 'tracking_disabled'];
        }

        $visitorId = $args['visitorId'] ?? '';
        $eventType = $args['eventType'] ?? '';
        $eventKey = $args['eventKey'] ?? null;
        $eventKey = is_scalar($eventKey) ? (string) $eventKey : null;

        $customerId = $this->customerIdResolver->resolveCustomerId($context);
        if (!$this->visitorEventRecorder->record($visitorId, $eventType, $eventKey, $customerId)) {
            return ['ok' => false, 'reason' => 'invalid_payload'];
        }

        return ['ok' => true];
    }
}

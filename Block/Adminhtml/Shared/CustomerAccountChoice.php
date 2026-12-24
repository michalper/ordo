<?php
declare(strict_types=1);

namespace Ordo\Automation\Block\Adminhtml\Shared;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Registry;

/**
 * The accounts to pick from when the email searched for has one on several websites, see
 * Controller\Adminhtml\CustomerLookupByEmailRegistrar. The layout sets "registry_prefix".
 */
class CustomerAccountChoice extends Template
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Registry $registry,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return array<int, string> customer id => website name, empty when there is nothing to pick
     */
    public function getAccounts(): array
    {
        /** @var array<int, string>|null $accounts */
        $accounts = $this->registry->registry($this->prefix() . '_accounts');

        return $accounts ?? [];
    }

    public function getAccountUrl(int $customerId): string
    {
        return $this->getUrl('*/*/index', [
            '_query' => [
                'email' => $this->registry->registry($this->prefix() . '_customer_email'),
                'customer_id' => $customerId,
            ],
        ]);
    }

    private function prefix(): string
    {
        $prefix = $this->getData('registry_prefix');

        return is_string($prefix) ? $prefix : '';
    }
}

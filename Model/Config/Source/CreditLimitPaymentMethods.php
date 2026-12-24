<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Config\Source;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;

/**
 * Payment methods switched on in at least one store. A chosen method that was switched off later
 * stays on the list, so saving the page doesn't drop it while its unpaid orders still count.
 */
class CreditLimitPaymentMethods implements OptionSourceInterface
{
    /** Magento's method for a zero total: nothing is owed, so there is nothing to choose. */
    private const string FREE = 'free';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly Config $config
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        $chosen = $this->config->getCreditLimitPaymentMethods();
        $labels = array_combine($chosen, $chosen);

        foreach ($this->storeManager->getStores() as $store) {
            $methods = $this->scopeConfig->getValue('payment', ScopeInterface::SCOPE_STORE, $store->getId());
            foreach (is_array($methods) ? $methods : [] as $code => $settings) {
                $code = (string) $code;
                $isOffered = is_array($settings) && !empty($settings['active']) && $code !== self::FREE;
                if (!$isOffered && !isset($labels[$code])) {
                    continue;
                }
                $title = is_array($settings) ? ($settings['title'] ?? '') : '';
                $labels[$code] = is_string($title) && $title !== '' ? $title . ' (' . $code . ')' : $code;
            }
        }
        asort($labels);

        $options = [];
        foreach ($labels as $code => $label) {
            $options[] = ['value' => (string) $code, 'label' => $label];
        }

        return $options;
    }
}

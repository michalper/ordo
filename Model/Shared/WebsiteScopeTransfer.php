<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Shared;

use Magento\Framework\Model\AbstractModel;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Websites of a campaign or segment in an export file. They are written as codes, because the same
 * website usually has another id in another shop.
 */
class WebsiteScopeTransfer
{
    public function __construct(private readonly StoreManagerInterface $storeManager)
    {
    }

    /**
     * @param iterable<AbstractModel> $websiteRows rows with a website_id
     * @return list<string>
     */
    public function toCodes(iterable $websiteRows): array
    {
        $codesById = array_flip($this->idsByCode());
        $codes = [];
        foreach ($websiteRows as $row) {
            $websiteId = $row->getData('website_id');
            $code = is_numeric($websiteId) ? $codesById[(int) $websiteId] ?? null : null;
            if ($code !== null) {
                $codes[] = (string) $code;
            }
        }

        return $codes;
    }

    /**
     * @param mixed $codes the "websites" value of the file
     * @return list<int>|null null when the file doesn't limit the websites, which means all of them;
     *     an empty list when it does, but none of them exists in this shop
     */
    public function toIds(mixed $codes): ?array
    {
        if (!is_array($codes) || $codes === []) {
            return null;
        }

        return array_values(array_intersect_key(
            $this->idsByCode(),
            array_flip(array_filter($codes, is_string(...)))
        ));
    }

    /**
     * @return array<string, int>
     */
    private function idsByCode(): array
    {
        $ids = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            $ids[(string) $website->getCode()] = (int) $website->getId();
        }

        return $ids;
    }
}

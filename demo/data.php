<?php
/**
 * Sample data for the demo store. setup.sh runs it as: php data.php catalog|orders|campaigns|reports
 */
declare(strict_types=1);

use Magento\Catalog\Api\CategoryLinkManagementInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ProductFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote\AddressFactory;
use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\RuleFactory;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\CalculateFunnelMetrics;
use Ordo\Automation\Cron\CalculateProductPerformance;
use Ordo\Automation\Cron\RecalculateReorderCyclesNightly;
use Ordo\Automation\Cron\RecomputeClvScores;
use Ordo\Automation\Cron\RecomputeCohortRetention;
use Ordo\Automation\Cron\RecomputeRfmScores;
use Ordo\Automation\Model\Campaign\CampaignImporter;

require '/data/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$om->get(StoreManagerInterface::class)->setCurrentStore(1);

const PASSWORD = 'ordo-Demo-123';
const PRODUCTS = [
    // sku, name, price, description
    ['coffee', 'Coffee Beans 1 kg', 24.00, 'Medium roast for the office coffee machine.'],
    ['cups', 'Paper Cups, 1000 pcs', 39.00, 'Recyclable 250 ml cups.'],
    ['paper', 'Copy Paper, 5 packs', 29.00, 'A4, 80 g, 2500 sheets.'],
    ['notebooks', 'Notebooks, 10 pcs', 35.00, 'Hardcover, lined, 96 pages.'],
    ['lamp', 'Desk Lamp', 59.00, 'Adjustable arm, warm and cold light.'],
    ['whiteboard', 'Whiteboard 120 x 90 cm', 119.00, 'Magnetic, with a pen tray.'],
    ['chair', 'Office Chair', 249.00, 'Adjustable back and armrests.'],
    ['desk', 'Standing Desk', 549.00, 'Electric, two motors, 140 x 70 cm.'],
];
const CUSTOMERS = [
    // first name, last name, company, days between orders, orders, products they buy
    ['Anna', 'Miller', 'Bright Studio', 14, 8, ['coffee', 'cups']],
    ['James', 'Carter', 'Carter Law', 30, 5, ['paper', 'notebooks']],
    ['Sofia', 'Rossi', 'Rossi Architects', 21, 6, ['paper', 'lamp', 'coffee']],
    ['David', 'Novak', 'Novak Logistics', 28, 4, ['chair', 'cups']],
    ['Emma', 'Wilson', 'Wilson Dental', 45, 3, ['coffee', 'whiteboard']],
    ['Lucas', 'Martin', 'Martin Events', 60, 2, ['desk', 'chair']],
];

function emailOf(array $customer): string
{
    return strtolower($customer[0]) . '@example.com';
}

$steps = [
    'catalog' => static function () use ($om): void {
        $category = $om->get(CategoryFactory::class)->create();
        $category->setName('Office')->setIsActive(true)->setIncludeInMenu(true)->setParentId(2)->setPath('1/2')->save();

        foreach (PRODUCTS as [$sku, $name, $price, $description]) {
            $image = '/data/pub/media/import/' . $sku . '.png';
            if (!is_dir(dirname($image))) {
                mkdir(dirname($image), 0777, true);
            }
            copy('/demo/images/' . $sku . '.png', $image);
            $product = $om->get(ProductFactory::class)->create();
            $product->setSku($sku)->setName($name)->setPrice($price)->setTypeId('simple')->setAttributeSetId(4)
                ->setWebsiteIds([1])->setStatus(1)->setVisibility(4)->setWeight(1)->setTaxClassId(0)
                ->setShortDescription($description)->setDescription($description)
                ->setStockData(['qty' => 1000, 'is_in_stock' => 1])
                ->addImageToMediaGallery($image, ['image', 'small_image', 'thumbnail'], true, false);
            $om->get(ProductRepositoryInterface::class)->save($product);
            $om->get(CategoryLinkManagementInterface::class)->assignProductToCategories($sku, [$category->getId()]);
        }

        $page = $om->get(PageRepositoryInterface::class)->getById('home');
        $page->setTitle('Ordo Demo Store')->setContentHeading('Office supplies')->setContent(
            '<p>A test store on your own computer. Emails land in <a href="http://localhost:8091">the test mailbox</a>, '
            . 'the campaigns are in <a href="http://localhost:8090/admin">the admin panel</a>.</p>'
            . '{{widget type="Magento\CatalogWidget\Block\Product\ProductsList" products_per_page="8" products_count="8" '
            . 'template="Magento_CatalogWidget::product/widget/content/grid.phtml" conditions_encoded="^[`1`:^['
            . '`type`:`Magento||CatalogWidget||Model||Rule||Condition||Combine`,`aggregator`:`all`,`value`:`1`,'
            . '`new_child`:``^]^]"}}'
        );
        $om->get(PageRepositoryInterface::class)->save($page);
    },

    'orders' => static function () use ($om): void {
        $db = $om->get(ResourceConnection::class)->getConnection();
        $dates = [];
        foreach (CUSTOMERS as $index => $row) {
            [$first, $last, $company, $interval, $count, $skus] = $row;
            $customer = $om->get(CustomerInterfaceFactory::class)->create();
            $customer->setEmail(emailOf($row))->setFirstname($first)->setLastname($last)->setWebsiteId(1)->setStoreId(1);
            // Ordo sends promotional emails only to customers who agreed to them. Joining the newsletter counts.
            $customer->getExtensionAttributes()->setIsSubscribed(true);
            $customer = $om->get(AccountManagementInterface::class)->createAccount($customer, PASSWORD);

            $address = $om->get(AddressInterfaceFactory::class)->create();
            $address->setCustomerId($customer->getId())->setFirstname($first)->setLastname($last)->setCompany($company)
                ->setStreet([(10 + $index) . ' Example Street'])->setCity('Berlin')->setPostcode('10115')->setCountryId('DE')
                ->setTelephone('030555010' . $index)->setIsDefaultBilling(true)->setIsDefaultShipping(true);
            $om->get(AddressRepositoryInterface::class)->save($address);
            $customer = $om->get(CustomerRepositoryInterface::class)->getById($customer->getId());

            for ($n = $count; $n > 0; --$n) {
                $carts = $om->get(CartRepositoryInterface::class);
                $quote = $carts->getActive(
                    $om->get(CartManagementInterface::class)->createEmptyCartForCustomer($customer->getId())
                );
                foreach ($skus as $position => $sku) {
                    $product = $om->get(ProductRepositoryInterface::class)->get($sku, false, 1);
                    $quote->addProduct($product, 1 + ($n + $position) % 3);
                }
                $saved = $om->get(AddressRepositoryInterface::class)->getById($customer->getDefaultShipping());
                foreach (['setBillingAddress', 'setShippingAddress'] as $setter) {
                    $quote->$setter($om->get(AddressFactory::class)->create()->importCustomerAddressData($saved));
                }
                $quote->getShippingAddress()->setCollectShippingRates(true)->collectShippingRates()
                    ->setShippingMethod('flatrate_flatrate');
                $quote->getPayment()->importData(['method' => 'checkmo']);
                $quote->collectTotals();
                $carts->save($quote);
                $orderId = (int) $om->get(CartManagementInterface::class)->placeOrder($quote->getId());
                $om->get(InvoiceOrderInterface::class)->execute($orderId, true);
                $dates[$orderId] = date('Y-m-d H:i:s', time() - 86400 * (($n - 1) * $interval + 2 + $index));
            }
            $db->update(
                'customer_entity',
                ['created_at' => date('Y-m-d H:i:s', time() - 86400 * ($count * $interval + 7))],
                ['entity_id = ?' => $customer->getId()]
            );
        }
        foreach ($dates as $orderId => $date) {
            $db->update('sales_order', ['created_at' => $date], ['entity_id = ?' => $orderId]);
            $db->update('sales_order_grid', ['created_at' => $date], ['entity_id = ?' => $orderId]);
            $db->update('sales_order_item', ['created_at' => $date], ['order_id = ?' => $orderId]);
            $db->update('sales_invoice', ['created_at' => $date], ['order_id = ?' => $orderId]);
            $db->update('sales_invoice_grid', ['created_at' => $date], ['order_id = ?' => $orderId]);
        }
        // The old orders must not start the campaigns created in the next step.
        $db->delete('queue_message', ['topic_name = ?' => 'ordo.automation.campaign.dispatch']);
        echo count($dates) . " orders\n";
    },

    'campaigns' => static function () use ($om): void {
        $rule = $om->get(RuleFactory::class)->create();
        $rule->setData([
            'name' => '10% off for a forgotten cart',
            'is_active' => 1,
            'website_ids' => [1],
            'customer_group_ids' => [0, 1, 2, 3],
            'coupon_type' => Rule::COUPON_TYPE_SPECIFIC,
            'use_auto_generation' => 1,
            'uses_per_coupon' => 1,
            'simple_action' => Rule::BY_PERCENT_ACTION,
            'discount_amount' => 10,
        ])->save();

        $email = static fn (string $message, string $topic = 'promotional'): array => [
            'type' => 'send_email',
            'params' => ['template' => 'ordo_campaign_generic', 'message' => $message, 'topic' => $topic],
            'delay_minutes' => 0,
        ];
        $campaigns = [
            [
                'name' => 'Welcome a new customer',
                'triggers' => [['trigger_event' => 'customer_registered', 'params' => []]],
                'actions' => [$email(
                    'Welcome to our store! Reply to this email if you need help with your first order.',
                    'account_updates'
                )],
            ],
            [
                'name' => 'Thank for a big order',
                'triggers' => [['trigger_event' => 'order_placed', 'params' => []]],
                'conditions' => [['type' => 'order_total_gte', 'params' => ['amount' => '500']]],
                'actions' => [
                    ['type' => 'add_tag', 'params' => ['tags' => ['big-order']], 'delay_minutes' => 0],
                    $email('Thank you for your big order! From now on you have your own account manager.'),
                ],
            ],
            [
                'name' => 'Discount for a forgotten cart',
                'triggers' => [['trigger_event' => 'cart_abandoned', 'params' => []]],
                'actions' => [
                    [
                        'type' => 'generate_coupon',
                        'params' => ['rule_id' => (string) $rule->getId(), 'prefix' => 'COMEBACK', 'valid_days' => '7'],
                        'delay_minutes' => 0,
                    ],
                    $email('You left something in your cart. Finish your order with 10% off.'),
                ],
            ],
        ];
        foreach ($campaigns as $campaign) {
            $om->get(CampaignImporter::class)->import(
                $campaign + ['export_type' => 'ordo_campaign', 'enabled' => true, 'conditions' => []]
            );
        }
    },

    // Ordo fills these reports at night. Fill them now, so there is something to see at once.
    'reports' => static function () use ($om): void {
        foreach ([
            RecomputeRfmScores::class,
            RecomputeClvScores::class,
            RecomputeCohortRetention::class,
            RecalculateReorderCyclesNightly::class,
            CalculateProductPerformance::class,
            CalculateFunnelMetrics::class,
        ] as $job) {
            $om->create($job)->execute();
        }
    },
];

$steps[$argv[1] ?? '']();

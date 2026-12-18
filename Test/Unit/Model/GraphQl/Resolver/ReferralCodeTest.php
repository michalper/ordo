<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\GraphQl\Resolver;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\UrlInterface;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\GraphQl\CustomerIdResolver;
use Ordo\Automation\Model\GraphQl\Resolver\ReferralCode;
use Ordo\Automation\Model\ReferralManager;
use PHPUnit\Framework\TestCase;

class ReferralCodeTest extends TestCase
{
    public function testACustomerGetsTheirCodeAndShareLink(): void
    {
        $manager = $this->createMock(ReferralManager::class);
        $manager->expects(self::once())->method('getOrCreateCode')->with(21)->willReturn('MIZ28FDP');
        $url = $this->createMock(UrlInterface::class);
        $url->expects(self::once())->method('getUrl')
            ->with('ordo/referral/track', ['_query' => ['ref' => 'MIZ28FDP']])
            ->willReturn('https://shop.test/ordo/referral/track/?ref=MIZ28FDP');

        self::assertSame(
            ['ok' => true, 'code' => 'MIZ28FDP', 'shareUrl' => 'https://shop.test/ordo/referral/track/?ref=MIZ28FDP'],
            $this->resolve($this->resolver($manager, $url, true), 21, UserContextInterface::USER_TYPE_CUSTOMER)
        );
    }

    public function testNoCodeIsCreatedWhenReferralsAreOffForTheStore(): void
    {
        $manager = $this->createMock(ReferralManager::class);
        $manager->expects(self::never())->method('getOrCreateCode');

        self::assertSame(
            ['ok' => false, 'reason' => 'referral_disabled'],
            $this->resolve(
                $this->resolver($manager, $this->createStub(UrlInterface::class), false),
                21,
                UserContextInterface::USER_TYPE_CUSTOMER
            )
        );
    }

    public function testAnAdminTokenIsNotACustomer(): void
    {
        $manager = $this->createMock(ReferralManager::class);
        $manager->expects(self::never())->method('getOrCreateCode');

        $this->expectException(GraphQlAuthorizationException::class);
        $this->resolve(
            $this->resolver($manager, $this->createStub(UrlInterface::class), true),
            21,
            UserContextInterface::USER_TYPE_ADMIN
        );
    }

    private function resolver(ReferralManager $manager, UrlInterface $url, bool $enabled): ReferralCode
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $config = $this->createMock(Config::class);
        $config->method('isReferralEnabled')->with(3)->willReturn($enabled);

        return new ReferralCode(new CustomerIdResolver(), $manager, $config, $url, $storeManager);
    }

    private function resolve(ReferralCode $resolver, int $userId, int $userType): mixed
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getUserId')->willReturn($userId);
        $context->method('getUserType')->willReturn($userType);

        return $resolver->resolve(
            $this->createStub(Field::class),
            $context,
            $this->createStub(ResolveInfo::class)
        );
    }
}

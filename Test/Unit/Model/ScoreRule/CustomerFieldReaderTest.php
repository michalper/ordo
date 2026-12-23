<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ScoreRule;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Api\AttributeInterface;
use Ordo\Automation\Model\ScoreRule\CustomerFieldReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CustomerFieldReaderTest extends TestCase
{
    #[DataProvider('builtInFields')]
    public function testABuiltInFieldIsReadThroughItsOwnGetter(
        string $code,
        string $getter,
        string|int $value,
        string $expected
    ): void {
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method($getter)->willReturn($value);
        $customer->expects(self::never())->method('getCustomAttribute');

        self::assertSame($expected, (new CustomerFieldReader())->read($customer, $code));
    }

    /**
     * @return iterable<string, array{string, string, string|int, string}>
     */
    public static function builtInFields(): iterable
    {
        yield 'group' => ['group_id', 'getGroupId', 2, '2'];
        yield 'website' => ['website_id', 'getWebsiteId', 1, '1'];
        yield 'store' => ['store_id', 'getStoreId', 3, '3'];
        yield 'email' => ['email', 'getEmail', 'a@example.com', 'a@example.com'];
        yield 'prefix' => ['prefix', 'getPrefix', 'Dr', 'Dr'];
        yield 'first name' => ['firstname', 'getFirstname', 'Ann', 'Ann'];
        yield 'middle name' => ['middlename', 'getMiddlename', 'Q', 'Q'];
        yield 'last name' => ['lastname', 'getLastname', 'Lee', 'Lee'];
        yield 'suffix' => ['suffix', 'getSuffix', 'Jr', 'Jr'];
        yield 'birth date' => ['dob', 'getDob', '1990-05-17', '1990-05-17'];
        yield 'gender' => ['gender', 'getGender', 1, '1'];
        yield 'VAT number' => ['taxvat', 'getTaxvat', 'PL123', 'PL123'];
        yield 'created at' => ['created_at', 'getCreatedAt', '2026-01-01', '2026-01-01'];
        yield 'updated at' => ['updated_at', 'getUpdatedAt', '2026-01-02', '2026-01-02'];
        yield 'created in' => ['created_in', 'getCreatedIn', 'Main', 'Main'];
        yield 'confirmation' => ['confirmation', 'getConfirmation', 'key', 'key'];
        yield 'billing' => ['default_billing', 'getDefaultBilling', '5', '5'];
        yield 'shipping' => ['default_shipping', 'getDefaultShipping', '6', '6'];
        yield 'auto group' => ['disable_auto_group_change', 'getDisableAutoGroupChange', 0, '0'];
    }

    public function testAnyOtherCodeIsACustomAttribute(): void
    {
        $attribute = $this->createStub(AttributeInterface::class);
        $attribute->method('getValue')->willReturn('gold');
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getCustomAttribute')->willReturnMap([['loyalty_tier', $attribute], ['other', null]]);

        self::assertSame('gold', (new CustomerFieldReader())->read($customer, 'loyalty_tier'));
        self::assertNull((new CustomerFieldReader())->read($customer, 'other'));
    }

    public function testAnEmptyFieldAndAListValueCountAsNoValue(): void
    {
        $attribute = $this->createStub(AttributeInterface::class);
        $attribute->method('getValue')->willReturn(['a', 'b']);
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getTaxvat')->willReturn(null);
        $customer->method('getCustomAttribute')->willReturn($attribute);

        self::assertNull((new CustomerFieldReader())->read($customer, 'taxvat'));
        self::assertNull((new CustomerFieldReader())->read($customer, 'list'));
    }
}

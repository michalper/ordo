<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Api;

/**
 * Customers who sign up in a separate storefront are new customers, accounts copied from another
 * system are not (docs/adr/0170). Needs ordo_automation/lifecycle/enabled.
 */
class CustomerSignUpApiTest extends AbstractApiTestCase
{
    /** @var int[] */
    private array $customerIds = [];

    protected function tearDown(): void
    {
        foreach ($this->customerIds as $customerId) {
            $this->asAdmin('DELETE', "/rest/V1/customers/{$customerId}");
        }
    }

    public function testACustomerWhoSignsUpOverRestIsNew(): void
    {
        [$status, $customer] = $this->anonymous('POST', '/rest/V1/customers', $this->account());
        self::assertSame(200, $status, (string) json_encode($customer));

        self::assertContains('new_customer', $this->tagsOf((int) $customer['id']));
    }

    public function testACustomerWhoSignsUpOverGraphQlIsNew(): void
    {
        $account = $this->account();
        [$status, $body] = $this->anonymous('POST', '/graphql', [
            'query' => 'mutation ($input: CustomerCreateInput!) {'
                . ' createCustomerV2(input: $input) { customer { email } } }',
            'variables' => ['input' => $account['customer'] + ['password' => $account['password']]],
        ]);
        self::assertSame(200, $status);
        self::assertArrayNotHasKey('errors', $body, (string) json_encode($body));

        $email = rawurlencode($account['customer']['email']);
        [, $found] = $this->asAdmin(
            'GET',
            '/rest/V1/customers/search?searchCriteria[filter_groups][0][filters][0][field]=email'
            . "&searchCriteria[filter_groups][0][filters][0][value]={$email}"
        );
        self::assertContains('new_customer', $this->tagsOf((int) $found['items'][0]['id']));
    }

    public function testAnAccountCreatedByAnotherSystemIsNot(): void
    {
        [$status, $customer] = $this->asAdmin('POST', '/rest/V1/customers', $this->account());
        self::assertSame(200, $status, (string) json_encode($customer));

        self::assertNotContains('new_customer', $this->tagsOf((int) $customer['id']));
    }

    /**
     * @return array{customer: array{email: string, firstname: string, lastname: string}, password: string}
     */
    private function account(): array
    {
        return [
            'customer' => [
                'email' => uniqid('ordo-sign-up-', true) . '@example.com',
                'firstname' => 'Sign',
                'lastname' => 'Up',
            ],
            'password' => 'Aa1!' . bin2hex(random_bytes(8)),
        ];
    }

    /**
     * @return string[]
     */
    private function tagsOf(int $customerId): array
    {
        $this->customerIds[] = $customerId;
        [$status, $tags] = $this->asAdmin('GET', "/rest/V1/ordo/customers/{$customerId}/tags");
        self::assertSame(200, $status);

        return $tags;
    }
}

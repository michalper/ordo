<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Action;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Ai\OllamaClient;
use Ordo\Automation\Model\Campaign\Action\GenerateAiContent;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GenerateAiContentTest extends TestCase
{
    private OllamaClient&\PHPUnit\Framework\MockObject\MockObject $ollamaClient;
    private Config&\PHPUnit\Framework\MockObject\Stub $config;
    private CustomerRepositoryInterface&\PHPUnit\Framework\MockObject\Stub $customerRepository;
    private GenerateAiContent $action;

    protected function setUp(): void
    {
        $this->ollamaClient = $this->createMock(OllamaClient::class);
        $this->config = $this->createStub(Config::class);
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getFirstname')->willReturn('Anna');
        $this->customerRepository = $this->createStub(CustomerRepositoryInterface::class);
        $this->customerRepository->method('getById')->willReturnCallback(
            static fn (int $id): CustomerInterface => $id === 7 ? $customer : throw new NoSuchEntityException()
        );
        $this->action = new GenerateAiContent($this->ollamaClient, $this->config, $this->customerRepository);
    }

    public function testFeatureDisabledFallsBackWithoutCallingOllama(): void
    {
        $this->config->method('isAiContentEnabled')->willReturn(false);
        $this->ollamaClient->expects(self::never())->method('generate');

        $context = [];
        $this->action->execute($context, ['prompt' => 'write something', 'fallback' => 'static text']);

        self::assertSame('static text', $context['ai_content_html']);
    }

    public function testMissingPromptFallsBackWithoutCallingOllama(): void
    {
        $this->config->method('isAiContentEnabled')->willReturn(true);
        $this->ollamaClient->expects(self::never())->method('generate');

        $context = [];
        $this->action->execute($context, ['fallback' => 'static text']);

        self::assertSame('static text', $context['ai_content_html']);
    }

    public function testSuccessfulGenerationWritesToDefaultOutputKey(): void
    {
        $this->config->method('isAiContentEnabled')->willReturn(true);
        $this->ollamaClient->expects(self::once())
            ->method('generate')
            ->with('Write a greeting for John')
            ->willReturn('Hi John, welcome back!');

        $context = ['customer_first_name' => 'John'];
        $this->action->execute($context, [
            'prompt' => 'Write a greeting for {{customer_first_name}}',
            'fallback' => 'Welcome back!',
        ]);

        self::assertSame('Hi John, welcome back!', $context['ai_content_html']);
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('firstNameContexts')]
    public function testTheCustomersFirstNameIsFilledIn(array $context, string $expectedPrompt): void
    {
        $this->config->method('isAiContentEnabled')->willReturn(true);
        $this->ollamaClient->expects(self::once())->method('generate')->with($expectedPrompt)->willReturn('text');

        $expectedContext = $context + ['ai_content_html' => 'text'];
        $this->action->execute($context, ['prompt' => 'Greet {{customer_first_name}}']);

        self::assertSame($expectedContext, $context, 'the name is not stored in the campaign context');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function firstNameContexts(): array
    {
        return [
            'loaded from the customer' => [['customer_id' => '7'], 'Greet Anna'],
            'already in the context' => [['customer_id' => 7, 'customer_first_name' => 'John'], 'Greet John'],
            'deleted customer' => [['customer_id' => 99], 'Greet {{customer_first_name}}'],
            'no customer' => [[], 'Greet {{customer_first_name}}'],
        ];
    }

    public function testTheCustomerIsNotLoadedForAPromptWithoutTheName(): void
    {
        $this->config->method('isAiContentEnabled')->willReturn(true);
        $this->ollamaClient->expects(self::once())->method('generate')->with('Greet everyone')->willReturn('text');
        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->expects(self::never())->method('getById');

        $context = ['customer_id' => 7];
        (new GenerateAiContent($this->ollamaClient, $this->config, $customerRepository))
            ->execute($context, ['prompt' => 'Greet everyone']);
    }

    public function testOllamaFailureFallsBackToStaticText(): void
    {
        $this->config->method('isAiContentEnabled')->willReturn(true);
        $this->ollamaClient->expects(self::once())->method('generate')->willReturn(null);

        $context = [];
        $this->action->execute($context, ['prompt' => 'write something', 'fallback' => 'static text']);

        self::assertSame('static text', $context['ai_content_html']);
    }

    public function testUnknownPlaceholderIsLeftLiteral(): void
    {
        $this->config->method('isAiContentEnabled')->willReturn(true);
        $this->ollamaClient->expects(self::once())
            ->method('generate')
            ->with('Hello {{unknown_key}}')
            ->willReturn('generated');

        $context = [];
        $this->action->execute($context, ['prompt' => 'Hello {{unknown_key}}']);

        self::assertSame('generated', $context['ai_content_html']);
    }

    public function testCustomOutputKeyIsRespected(): void
    {
        $this->config->method('isAiContentEnabled')->willReturn(true);
        $this->ollamaClient->expects(self::once())->method('generate')->willReturn('generated');

        $context = [];
        $this->action->execute($context, ['prompt' => 'x', 'output_key' => 'custom_key']);

        self::assertSame('generated', $context['custom_key']);
        self::assertArrayNotHasKey('ai_content_html', $context);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetParamFieldsListsPromptAndOutputKey(): void
    {
        self::assertSame(
            ['prompt', 'output_key', 'fallback'],
            array_column($this->action->getParamFields(), 'name')
        );
    }
}

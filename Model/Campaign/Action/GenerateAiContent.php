<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Action;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Ordo\Automation\Api\Campaign\ActionInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Ai\OllamaClient;

/**
 * Params: {"prompt": "Write a one-sentence...", "output_key": "ai_content_html", "fallback":
 * "static text"}. Closes ROADMAP.md's "Local LLM (Ollama) content generation" gap: personalizes
 * content per customer from context already in the dispatch (tags, RFM/CLV, order history, ...)
 * without any data leaving the store — same "no external MA subscription" positioning as the
 * rest of this module.
 *
 * Same always-write-something-into-context convention as AddDynamicContent/
 * AddProductRecommendations: output_key defaults to "ai_content_html" so a "send_email" action
 * later on the same campaign can render {{var ai_content_html|raw}} with no per-campaign wiring.
 *
 * Fail-soft on every possible way this can go wrong (feature disabled, no prompt configured, the
 * local Ollama instance unreachable or timing out) — falls back to the campaign author's own
 * static "fallback" text rather than ever blocking or failing the dispatch. A local LLM call is
 * strictly a nice-to-have layered on top of a working campaign, not a new point of failure for
 * one.
 */
class GenerateAiContent implements ActionInterface
{
    private const string DEFAULT_OUTPUT_KEY = 'ai_content_html';
    private const string FIRST_NAME_KEY = 'customer_first_name';
    private const string PLACEHOLDER_PATTERN = '/\{\{([a-zA-Z0-9_]+)\}\}/';

    public function __construct(
        private readonly OllamaClient $ollamaClient,
        private readonly Config $config,
        private readonly CustomerRepositoryInterface $customerRepository
    ) {
    }

    public function execute(array &$context, array $params): void
    {
        $outputKey = (string) ($params['output_key'] ?? self::DEFAULT_OUTPUT_KEY);
        $fallback = (string) ($params['fallback'] ?? '');
        $promptTemplate = trim((string) ($params['prompt'] ?? ''));

        if (!$this->config->isAiContentEnabled() || $promptTemplate === '') {
            $context[$outputKey] = $fallback;
            return;
        }

        $prompt = $this->fillPlaceholders(
            $promptTemplate,
            $context + $this->customerFirstName($promptTemplate, $context)
        );
        $generated = $this->ollamaClient->generate($prompt);

        $context[$outputKey] = $generated ?? $fallback;
    }

    /**
     * Replaces {{context_key}} in the prompt template with the matching scalar value already in
     * the campaign dispatch context (e.g. {{customer_id}}, {{order_total}}, a segment/RFM tag
     * set earlier in the same chain) - an unknown or non-scalar key is left as literal text
     * rather than silently dropped, so a typo'd placeholder is visible in the generated output
     * instead of disappearing without a trace.
     *
     * @param array<string, mixed> $context
     */
    private function fillPlaceholders(string $template, array $context): string
    {
        return (string) preg_replace_callback(
            self::PLACEHOLDER_PATTERN,
            static function (array $matches) use ($context): string {
                $value = $context[$matches[1]] ?? null;
                return is_scalar($value) ? (string) $value : $matches[0];
            },
            $template
        );
    }

    /**
     * No trigger puts the customer's name in the context, so it is loaded here, the way SendEmail
     * does for its own templates - only for a prompt that uses it.
     *
     * @param array<string, mixed> $context
     * @return array<string, string>
     */
    private function customerFirstName(string $template, array $context): array
    {
        $customerId = $context['customer_id'] ?? null;
        if (!is_numeric($customerId) || !str_contains($template, '{{' . self::FIRST_NAME_KEY . '}}')) {
            return [];
        }

        try {
            $customer = $this->customerRepository->getById((int) $customerId);
        } catch (LocalizedException) {
            return [];
        }

        return [self::FIRST_NAME_KEY => (string) $customer->getFirstname()];
    }

    public function getParamFields(): array
    {
        return [
            [
                'name' => 'prompt',
                'label' => (string) __('Prompt'),
                'notice' => (string) __(
                    'Reference dispatch context with {{placeholders}}, e.g. '
                    . '{{customer_first_name}}. Calls the self-hosted Ollama instance '
                    . 'configured under Stores > Configuration > Ordo Automation > AI '
                    . 'Content.'
                ),
            ],
            [
                'name' => 'output_key',
                'label' => (string) __('Output variable name'),
                'notice' => (string) __(
                    'A later "Send Email" action in this same chain can render the '
                    . 'result with {{var <output variable name>|raw}}. Defaults to '
                    . '"ai_content_html" if left blank.'
                ),
            ],
            [
                'name' => 'fallback',
                'label' => (string) __('Fallback text'),
                'notice' => (string) __(
                    'Used instead of a real Ollama response whenever AI content '
                    . 'generation is disabled, unconfigured, or the local instance '
                    . 'times out - the send is never blocked by this action.'
                ),
            ],
        ];
    }
}

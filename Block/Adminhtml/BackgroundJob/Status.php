<?php
declare(strict_types=1);

namespace Ordo\Automation\Block\Adminhtml\BackgroundJob;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;

/**
 * "Run now" button plus the job's status line for a queued store-wide admin job
 * (Model\Queue\BackgroundJobPublisher): "queued"/"running" while it waits or runs, otherwise when
 * it last finished and with what result. Configured per page in layout XML: `job_code`,
 * `run_route` (the controller that queues it), `status_route` (the JSON status endpoint polled by
 * view/adminhtml/web/js/background-job-status.js) and `button_label`. With `confirm_text` the button asks first and the job is
 * requested with POST. Rendering costs one primary-key read.
 */
class Status extends Template
{
    /** @var string */
    protected $_template = 'Ordo_Automation::background_job/status.phtml';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly BackgroundJobState $jobState,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getRunUrl(): string
    {
        return $this->getUrl($this->stringData('run_route'));
    }

    public function getStatusUrl(): string
    {
        return $this->getUrl($this->stringData('status_route'));
    }

    public function getButtonLabel(): string
    {
        // Not translate="true" in the layout: Magento caches the layout for all languages together.
        return (string) __($this->stringData('button_label'));
    }

    /**
     * The question asked before the job is started, empty for none.
     */
    public function getConfirmText(): string
    {
        $text = $this->stringData('confirm_text');

        return $text === '' ? '' : (string) __($text);
    }

    /**
     * @return array{status: string, finished_at: string|null, result: string|null}
     */
    public function getJobStatus(): array
    {
        return $this->jobState->getStatus($this->stringData('job_code'));
    }

    private function stringData(string $key): string
    {
        $value = $this->getData($key);

        return is_string($value) ? $value : '';
    }
}

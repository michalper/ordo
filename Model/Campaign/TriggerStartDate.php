<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign;

use Magento\Framework\Exception\LocalizedException;

/**
 * The start date an admin types for a scheduled campaign or a segment blast. The scanner reads only
 * one format, so a date typed a little differently is rewritten to it on save and anything else is
 * refused: it would never start the campaign, and nobody would be told.
 */
class TriggerStartDate
{
    private const string FORMAT = 'Y-m-d H:i:s';

    private const array ACCEPTED_FORMATS = [self::FORMAT, 'Y-m-d H:i', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i', 'Y-m-d'];

    /**
     * @throws LocalizedException when the params hold a start date nobody can read
     */
    public function normalize(string $paramsJson): string
    {
        $params = json_decode($paramsJson, true);
        $typed = is_array($params) ? ($params['scheduled_at'] ?? '') : '';
        if (!is_array($params) || $typed === '') {
            return $paramsJson;
        }

        $params['scheduled_at'] = $this->parse(is_string($typed) ? $typed : '');

        return json_encode($params) ?: $paramsJson;
    }

    private function parse(string $typed): string
    {
        foreach (self::ACCEPTED_FORMATS as $format) {
            // "!" sets what the format leaves out to zero, not to the current time.
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $typed);
            // The second check refuses days that don't exist: PHP turns February 30 into March 2.
            if ($date !== false && $date->format($format) === $typed) {
                return $date->format(self::FORMAT);
            }
        }

        throw new LocalizedException(__('The start date must look like this: 2026-11-28 09:00:00.'));
    }
}

<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign;

use Ordo\Automation\Model\Campaign\ParamFieldsNormalizer;
use PHPUnit\Framework\TestCase;

class ParamFieldsNormalizerTest extends TestCase
{
    private const FIELDS = [
        ['name' => 'event_type'],
        ['name' => 'event_key'],
        ['name' => 'within_days'],
    ];

    /**
     * The admin cleared an optional field ("leave empty = any product") - the form still posts
     * the old params_json, so the value used to come straight back after saving.
     */
    public function testAFieldPostedEmptyRemovesTheOldValue(): void
    {
        $json = ParamFieldsNormalizer::normalizeRowParams([
            'params_json' => '{"event_type":"cart_add","event_key":"ABC-1","within_days":"14"}',
            'event_type' => 'cart_add',
            'event_key' => '  ',
            'within_days' => '14',
        ], self::FIELDS);

        self::assertSame(['event_type' => 'cart_add', 'within_days' => '14'], json_decode($json, true));
    }

    public function testAFieldNotPostedAtAllKeepsTheValueFromParamsJson(): void
    {
        $json = ParamFieldsNormalizer::normalizeRowParams([
            'params_json' => '{"event_type":"cart_add","event_key":"ABC-1"}',
            'event_type' => 'cart_add',
        ], self::FIELDS);

        self::assertSame(['event_type' => 'cart_add', 'event_key' => 'ABC-1'], json_decode($json, true));
    }

    public function testClearingTheOnlyParamSavesAnEmptyObject(): void
    {
        self::assertSame('{}', ParamFieldsNormalizer::normalizeRowParams(
            ['params_json' => '{"event_key":"ABC-1"}', 'event_key' => ''],
            self::FIELDS
        ));
    }
}

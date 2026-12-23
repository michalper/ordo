<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel\Campaign;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Ordo\Automation\Model\ParamsMap;

class Action extends AbstractDb
{
    /**
     * Params key of a 'split' action: when its current variants were saved. Only later sends count
     * towards the automatic winner (Model\Campaign\SplitWinnerCalculator, docs/adr/0145).
     */
    public const string TEST_STARTED_AT = 'test_started_at';

    protected function _construct(): void
    {
        $this->_init('ordo_campaign_action', 'entity_id');
    }

    protected function _beforeSave(AbstractModel $object)
    {
        if ($object->getData('type') === 'split' && is_string($object->getData('params'))) {
            $this->stampTestStart($object, ParamsMap::fromJson($object->getData('params')));
        }

        return parent::_beforeSave($object);
    }

    /**
     * New or changed variants start a new test now. Unchanged ones keep the date they have, or
     * none for a test saved before the date was recorded, which goes on counting every send.
     *
     * @param array<string, mixed> $params
     */
    private function stampTestStart(AbstractModel $object, array $params): void
    {
        $saved = $this->savedParams($object);
        unset($params[self::TEST_STARTED_AT]);

        // Loose comparison: a form posts numbers as strings.
        if (($saved['variants'] ?? null) != ($params['variants'] ?? null)) {
            $params[self::TEST_STARTED_AT] = date('Y-m-d H:i:s');
        } elseif (isset($saved[self::TEST_STARTED_AT])) {
            $params[self::TEST_STARTED_AT] = $saved[self::TEST_STARTED_AT];
        }

        $object->setData('params', (string) json_encode($params));
    }

    /**
     * @return array<string, mixed> empty for an action that isn't saved yet
     */
    private function savedParams(AbstractModel $object): array
    {
        $id = $object->getId();
        $connection = $this->getConnection();
        if (!is_numeric($id) || !$connection instanceof AdapterInterface) {
            return [];
        }

        return ParamsMap::fromJson((string) $connection->fetchOne(
            $connection->select()->from($this->getMainTable(), ['params'])->where('entity_id = ?', (int) $id)
        ));
    }
}

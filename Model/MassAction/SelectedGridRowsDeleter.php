<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\MassAction;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Magento\Ui\Component\MassAction\Filter;

/**
 * Deletes the rows an admin selected in a UI-component grid's mass action, by id, in chunks.
 *
 * Magento's own Filter::getCollection() is not used: for "select all" it loads every row of the
 * grid's data provider into memory to collect the ids, and the caller then loads and deletes each
 * row as a model - on a 300k-row message log that runs out of memory before deleting anything.
 * Here the selection and the grid's own filters are applied to the grid's data provider the same
 * way Filter does, but only the ids are read (one query), and they are deleted with one DELETE per
 * CHUNK_SIZE ids. Only for entities whose delete has no side effects beyond the row itself and its
 * ON DELETE CASCADE children (no _afterDelete logic, plugins or delete observers).
 */
class SelectedGridRowsDeleter
{
    public const int CHUNK_SIZE = 1000;

    public function __construct(
        private readonly Filter $filter,
        private readonly RequestInterface $request
    ) {
    }

    /**
     * @param AbstractDb $resource the resource model of the grid's rows - its main table and id field
     * @return int how many rows were deleted
     * @throws LocalizedException when nothing was selected
     */
    public function delete(AbstractDb $resource): int
    {
        $ids = $this->getSelectedIds();
        $connection = $resource->getConnection();
        if ($connection === false) {
            throw new LocalizedException(__('This grid does not support deleting rows in bulk.'));
        }

        $deleted = 0;
        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            $deleted += $connection->delete(
                $resource->getMainTable(),
                [$resource->getIdFieldName() . ' IN (?)' => $chunk]
            );
        }

        return $deleted;
    }

    /**
     * The ids of the selected rows, for a mass action that does something else than delete them.
     *
     * @return list<int>
     * @throws LocalizedException when nothing was selected
     */
    public function getSelectedIds(): array
    {
        $selected = $this->request->getParam(Filter::SELECTED_PARAM);
        $excluded = $this->request->getParam(Filter::EXCLUDED_PARAM);
        $selectAll = $excluded === 'false';

        if (!$selectAll && !$this->isNonEmptyArray($excluded) && !$this->isNonEmptyArray($selected)) {
            throw new LocalizedException(__('An item needs to be selected. Select and try again.'));
        }

        // Adds the "these ids" / "all but these ids" filter to the grid's data provider (preparing
        // the grid component, which applies its filters and search). A plain "select all" adds no
        // filter, so Filter leaves the component unprepared - prepare it here for the grid filters.
        $this->filter->applySelectionOnTargetProvider();
        $component = $this->filter->getComponent();
        if ($selectAll) {
            $this->filter->prepareComponent($component);
        }

        $searchResult = $component->getContext()->getDataProvider()->getSearchResult();
        if (!$searchResult instanceof AbstractCollection) {
            throw new LocalizedException(__('This grid does not support deleting rows in bulk.'));
        }

        return array_values(array_unique(array_map(
            static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
            $searchResult->getAllIds()
        )));
    }

    private function isNonEmptyArray(mixed $value): bool
    {
        return is_array($value) && $value !== [];
    }
}

<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * An admin listing without a paging component never sends a page size to its data provider, so
 * the grid loads the whole table on every visit. That passes every schema check and only shows up
 * on a large store, as a grid that times out or runs out of memory (the Message Log grid ran out
 * of memory at 300k rows this way).
 */
class ListingPagingTest extends TestCase
{
    public function testEveryListingDeclaresPagingInItsToolbar(): void
    {
        $files = glob(dirname(__DIR__, 3) . '/view/adminhtml/ui_component/*_listing.xml');
        self::assertIsArray($files);
        self::assertGreaterThan(20, count($files));

        $missing = [];
        foreach ($files as $file) {
            if (basename($file) === 'customer_listing.xml') {
                // Adds a filter to Magento's own grid, which declares its paging itself.
                continue;
            }
            $listing = simplexml_load_file($file);
            self::assertNotFalse($listing, basename($file) . ' is not valid XML');
            if ($listing->xpath('/listing/listingToolbar/paging') === []) {
                $missing[] = basename($file);
            }
        }

        self::assertSame([], $missing, 'Listings without <paging> in their <listingToolbar> load the whole table');
    }
}

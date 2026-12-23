<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * A listing column can declare a <filter>, but the admin only sees it when the listing's toolbar
 * has a <filters> component. Without it the declaration does nothing and nobody notices.
 */
class ListingFiltersTest extends TestCase
{
    public function testEveryListingWithFilterableColumnsShowsTheFilterBar(): void
    {
        $files = glob(dirname(__DIR__, 3) . '/view/adminhtml/ui_component/*_listing.xml');
        self::assertIsArray($files);
        self::assertGreaterThan(20, count($files));

        $missing = [];
        foreach ($files as $file) {
            $listing = simplexml_load_file($file);
            self::assertNotFalse($listing, basename($file) . ' is not valid XML');
            if ($listing->xpath('//column/settings/filter[. != "false"]') !== []
                && $listing->xpath('/listing/listingToolbar/filters') === []
            ) {
                $missing[] = basename($file);
            }
        }

        self::assertSame([], $missing, 'Listings with filterable columns but no <filters> in <listingToolbar>');
    }
}

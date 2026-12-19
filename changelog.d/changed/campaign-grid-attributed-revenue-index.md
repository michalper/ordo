- Campaign grid's "Attributed revenue" column is read straight from an index (about 80 ms instead
  of 0.4-0.7 s for half a million attribution rows), and no longer counts orders it never shows.

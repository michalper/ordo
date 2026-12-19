- "Purchased product" and "purchased from category" segments are found much faster on stores with
  a long order history: the order line table gets two lookup indexes, so these checks no longer
  read every order line. Upgrading adds the indexes once (a few seconds per million order lines,
  orders can still be placed meanwhile); no columns are changed.

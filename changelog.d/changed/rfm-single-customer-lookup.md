- RFM percentile campaign conditions and the Customer 360 RFM score now look up only the one
  customer being checked instead of loading every customer's stored score, so each check takes a
  millisecond instead of reading tens of thousands of rows. Results are unchanged.

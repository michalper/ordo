- Product recommendations in campaign emails now always show the current price. The background
  process that sends campaigns kept every recommended product in memory for as long as it ran, so
  a price changed after it started was not reflected (and its memory use kept growing with every
  product it had ever recommended).

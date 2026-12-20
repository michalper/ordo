- Product feed generation (Google Merchant, Meta catalog, AI agent feed) no longer keeps every
  product of every enabled feed in memory while it walks the catalogue: on a 20,000-product store
  with all three feeds enabled peak memory drops from 412 MB to 264 MB. The feeds themselves are
  byte-for-byte unchanged, except that a product whose text cannot be encoded as JSON is now left
  out of the AI agent feed instead of making that whole feed empty.

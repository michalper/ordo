- Product recommendations (order success page, on-site recommendation blocks, recommendation
  emails) no longer rank the whole order history on every page view. The store's best-seller list
  is recalculated hourly in the background and read from there, so the success page stays fast on
  big stores (about 11 s to under 0.1 s on 500k orders). A product that just started selling
  joins the best-seller list at the next hourly run.

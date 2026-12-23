- The automatic A/B test winner is chosen from the current test only. After you changed the variants,
  the results of the previous test could decide the new one within an hour. Changing a variant's
  content or weight now starts the count again; saving a campaign without touching them doesn't.
- The A/B test winner "by revenue" compares revenue per sent message. It used to compare the total,
  so the variant with more traffic won.
- The A/B test winner by click-through rate ignores messages that were never sent (failed, held back
  by the frequency cap, or to customers who opted out).
- Canceled orders no longer help an A/B test variant win.

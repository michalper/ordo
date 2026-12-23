- Minimum amounts typed with a comma or with spaces ("500,00", "1 000", "1 000,50") now work. The
  order total, cart subtotal and refund total conditions read them as zero and matched every order,
  and the lifetime total and projected lifetime value conditions matched nobody. An empty order, cart
  or refund minimum still means no minimum; one that isn't a clear number ("abc", "1,000") now
  matches nothing, so check your campaigns if you typed one that way.

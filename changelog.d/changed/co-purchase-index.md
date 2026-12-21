- Product recommendations ("customers who also bought") load in milliseconds instead of several
  seconds on large stores. They are now worked out in the background every hour and stored,
  instead of being calculated from the whole order history every time a page or email needs them.
  New recommendations can lag new orders by a few hours.

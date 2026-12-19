- Message Log grid now loads one page of rows at a time and shows a pager. It used to load the
  whole log on every visit, which ran out of memory on a store with a few hundred thousand sent
  messages. Its row count (and the Conversations grid's) no longer looks up every row's customer
  unless you filter by customer.

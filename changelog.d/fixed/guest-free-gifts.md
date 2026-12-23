- Guests can pick a free gift. Two new API addresses, `/V1/ordo/guest-carts/:cartId/free-gift-eligibility` and
  `/V1/ordo/guest-carts/:cartId/free-gifts`, take the guest cart id and need no login. The existing ones
  refused everyone without a customer account.

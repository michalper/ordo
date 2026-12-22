- Coupon and loyalty points expiry reminders are handed to the bulk campaign queue in batches
  instead of running every campaign inside the scheduled job, so many reminders due at once no
  longer hold up other jobs. They are not used up while no campaign listens for them.

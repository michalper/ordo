- Campaigns started by the "Webhook Received" trigger can now reach a customer. Put `customer_id`,
  `customer_email` or `email` of a registered customer at the top level of the JSON you send, and the
  emails, tags and other steps of the campaign apply to that customer. Before, such a campaign ran
  but every step that needs a customer was skipped. **Check your webhook campaigns before updating:** if the
  data you send already names a registered customer, they will start getting messages.

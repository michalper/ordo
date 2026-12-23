- The "Send Webhook" step sent the event name `campaign_action` when its event name was left blank.
  It now sends the name of the trigger that started the campaign, e.g. `order_placed`, as its hint
  says. If your system filters on `campaign_action`, type that name into the step to keep it.

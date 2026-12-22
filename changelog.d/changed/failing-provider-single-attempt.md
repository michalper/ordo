- When the email, SMS, WhatsApp, push or webhook provider is down, campaign sends no longer hold up
  the queue: after 10 failed sends in a row each further one gets a single quick attempt and goes
  to the existing retry list, until the provider answers again.

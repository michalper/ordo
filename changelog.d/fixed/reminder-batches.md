- Reorder reminders and offer expiry reminders: a large backlog of due reminders (for example on
  the first run after turning them on) is no longer loaded all at once, which could take minutes
  and run out of memory. Reminders are handled 500 at a time, each run stops after about four
  minutes, and the rest go out on the next run.
